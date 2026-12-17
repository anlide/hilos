import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  createHilosContactsAdmin,
  createHilosContactsBlockDelete,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACTS_BLOCK_DELETE_ACTION,
  HILOS_CONTACTS_BLOCK_DELETE_COPY,
  type HilosContactsAdminContext,
} from '../../../src/admin/contacts/index.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import {
  ActionError,
  ActionLifecycle,
} from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ingest } from '../../../src/state/normalizer.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { readWireContract } from '../../wireContract/wireContract.js'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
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

function contactFields(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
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

/** Real HilosConnection, ActionLifecycle, ScopeManager and admin Contacts state. */
function setup(seed = true) {
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const sent: Array<Record<string, unknown>> = []
  const rawSent: string[] = []
  const socket: WebSocketLike = {
    send: (text) => {
      const serialized = String(text)
      rawSent.push(serialized)
      sent.push(JSON.parse(serialized))
    },
    close: () => {},
    addEventListener: (name, listener) => listeners.set(name, listener),
  }
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const actions = new ActionLifecycle(connection)
  const scopes = new ScopeManager()
  const page = scopes.openPage(HilosPages.CONTACTS)
  const context: HilosContactsAdminContext = { scopes, actions }
  const state = createHilosContactsAdmin(context)
  const remove = createHilosContactsBlockDelete(context, state)

  if (seed) {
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
        [HILOS_ADMIN_CONTACTS_LIST]: {
          items: [
            {
              itemKey: 1,
              slots: { [CONTACTS_SLOT]: contactFields() },
            },
            {
              itemKey: 2,
              slots: {
                [CONTACTS_SLOT]: contactFields({
                  id: 2,
                  blockId: 1,
                  type: 'phone',
                  typeLabel: 'Phone',
                  label: 'Private line',
                  value: '+1 555 123 4567',
                  icon: 'bi-telephone',
                  href: 'tel:+15551234567',
                  position: 2,
                  visible: false,
                }),
              },
            },
          ],
        },
      },
    })
  }

  const failures: unknown[] = []
  const results: unknown[] = []
  const run: HilosActionRun = vi.fn(async (handle) => {
    try {
      results.push(await handle.done)
      return true
    } catch (error) {
      failures.push(error)
      return false
    }
  })

  connection.connect()
  listeners.get('open')?.({})
  remove.start()
  cleanups.push(() => {
    remove.dispose()
    connection.close()
  })

  return {
    remove,
    state,
    actions,
    scopes,
    page,
    run,
    results,
    failures,
    sent,
    rawSent,
    receive(text: string) {
      listeners.get('message')?.({ data: text })
    },
    reply(requestId = String(sent.at(-1)?.requestId), success = true) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACTS_BLOCK_DELETE_ACTION,
            requestId,
            ...(success
              ? { message: 'Block "General" deleted.' }
              : {
                  reason:
                    'The contact block or its contacts changed. Close this window and confirm again.',
                }),
          },
        }),
      })
    },
  }
}

describe('createHilosContactsBlockDelete', () => {
  it('shares the approved action name and confirmation copy for 0, 1, and N contacts', () => {
    expect(HILOS_CONTACTS_BLOCK_DELETE_ACTION).toBe(
      'hilos_contacts_block_delete',
    )
    expect(HILOS_CONTACTS_BLOCK_DELETE_COPY).toMatchObject({
      open: 'Delete block',
      title: 'Delete block',
      confirm: 'Delete',
      cancel: 'Cancel',
      refusalTitle: "Couldn't delete the block",
      deleted: 'The contact block no longer exists.',
      changed:
        'The contact block or its contacts changed. Close this window and confirm again.',
    })
    expect(HILOS_CONTACTS_BLOCK_DELETE_COPY.openForBlock('General')).toBe(
      'Delete block General',
    )
    expect(HILOS_CONTACTS_BLOCK_DELETE_COPY.body('Empty block', 0)).toBe(
      'Block "Empty block" has no contacts and will be deleted.',
    )
    expect(HILOS_CONTACTS_BLOCK_DELETE_COPY.body('Support', 1)).toBe(
      'Block "Support" and its 1 contact will be deleted.',
    )
    expect(HILOS_CONTACTS_BLOCK_DELETE_COPY.body('General', 2)).toBe(
      'Block "General" and its 2 contacts will be deleted.',
    )
    expect(HILOS_CONTACTS_BLOCK_DELETE_COPY.body('Regional', 5)).toBe(
      'Block "Regional" and its 5 contacts will be deleted.',
    )
  })

  it('captures title and full contact count (including hidden contacts) on open and clears on close', () => {
    const h = setup()

    h.remove.open(1)
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toEqual({
      id: 1,
      expectedTitle: 'General',
      expectedContactCount: 2,
    })
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(true)

    h.remove.close()
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.target.get()).toBeNull()
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.submitAvailable.get()).toBe(false)

    h.remove.open(2)
    expect(h.remove.target.get()).toEqual({
      id: 2,
      expectedTitle: 'Empty block',
      expectedContactCount: 0,
    })
  })

  it('does not open while loading, on another page, or for missing or invalid block ids', async () => {
    const unloaded = setup(false)
    unloaded.remove.open(1)
    expect(unloaded.remove.openState.get()).toBe(false)

    const h = setup()
    for (const badId of [0, -1, 1.5, 999]) {
      h.remove.open(badId)
      expect(h.remove.openState.get()).toBe(false)
    }

    h.scopes.openPage(HilosPages.DASHBOARD)
    h.remove.open(1)
    expect(h.remove.openState.get()).toBe(false)
    await h.remove.submit(h.run)
    expect(h.run).not.toHaveBeenCalled()
  })

  it('keeps submit available when block description/position or existing contact fields change without title or count drift', () => {
    const h = setup()
    h.remove.open(1)
    const captured = h.remove.target.get()

    ingest(h.page, {
      entities: {
        [CONTACT_BLOCKS_SLOT]: {
          id: 1,
          description: 'Updated description',
          position: 5,
        },
        [CONTACTS_SLOT]: {
          id: 2,
          label: 'Renamed private line',
          value: '+1 555 999 0000',
          position: 4,
          visible: true,
        },
      },
    })

    expect(h.remove.target.get()).toBe(captured)
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(true)
  })

  it('raises a sticky conflict when the block title changes until closed and reopened', async () => {
    const h = setup()
    h.remove.open(1)
    const captured = h.remove.target.get()

    ingest(h.page, {
      entities: {
        [CONTACT_BLOCKS_SLOT]: {
          id: 1,
          title: 'General renamed',
        },
      },
    })

    expect(h.remove.notice.get()).toEqual({
      kind: 'conflict',
      text: HILOS_CONTACTS_BLOCK_DELETE_COPY.changed,
    })
    expect(h.remove.target.get()).toBe(captured)
    expect(h.remove.submitAvailable.get()).toBe(false)
    await h.remove.submit(h.run)
    expect(h.run).not.toHaveBeenCalled()

    // Reverting the title does not clear the conflict on the already-open dialog.
    ingest(h.page, {
      entities: {
        [CONTACT_BLOCKS_SLOT]: {
          id: 1,
          title: 'General',
        },
      },
    })
    expect(h.remove.notice.get()?.kind).toBe('conflict')
    expect(h.remove.canSubmit.get()).toBe(false)

    h.remove.close()
    h.remove.open(1)
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.canSubmit.get()).toBe(true)
  })

  it.each(['added', 'removed', 'moved'])(
    'raises a conflict when a contact is %s in the captured block',
    async (change) => {
      const h = setup()
      h.remove.open(1)

      if (change === 'added') {
        ingest(h.page, {
          lists: {
            [HILOS_ADMIN_CONTACTS_LIST]: {
              items: [
                {
                  itemKey: 3,
                  slots: {
                    [CONTACTS_SLOT]: contactFields({
                      id: 3,
                      blockId: 1,
                      value: 'third@example.com',
                      position: 3,
                    }),
                  },
                },
              ],
            },
          },
        })
      } else if (change === 'removed') {
        ingest(h.page, {
          lists: {
            [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [2] },
          },
        })
      } else {
        ingest(h.page, {
          entities: {
            [CONTACTS_SLOT]: { id: 2, blockId: 2 },
          },
        })
      }

      expect(h.remove.notice.get()).toEqual({
        kind: 'conflict',
        text: HILOS_CONTACTS_BLOCK_DELETE_COPY.changed,
      })
      expect(h.remove.submitAvailable.get()).toBe(false)
      await h.remove.submit(h.run)
      expect(h.run).not.toHaveBeenCalled()
    },
  )

  it('switches to deleted when the block disappears and does not downgrade deleted to conflict', async () => {
    const h = setup()
    h.remove.open(1)
    const captured = h.remove.target.get()

    // Conflict first, then deletion escalates to deleted.
    ingest(h.page, {
      entities: { [CONTACT_BLOCKS_SLOT]: { id: 1, title: 'Changed first' } },
    })
    expect(h.remove.notice.get()?.kind).toBe('conflict')

    ingest(h.page, {
      lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] } },
    })
    expect(h.remove.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_CONTACTS_BLOCK_DELETE_COPY.deleted,
    })
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toBe(captured)
    expect(h.remove.submitAvailable.get()).toBe(false)
    await h.remove.submit(h.run)
    expect(h.run).not.toHaveBeenCalled()

    // Reappearing with a changed title must not downgrade deleted to conflict.
    ingest(h.page, {
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            {
              itemKey: 1,
              slots: {
                [CONTACT_BLOCKS_SLOT]: blockFields({
                  id: 1,
                  title: 'Recreated',
                }),
              },
            },
          ],
        },
      },
    })
    expect(h.remove.notice.get()?.kind).toBe('deleted')
    expect(h.remove.canSubmit.get()).toBe(false)
  })

  it('locks synchronously, dispatches the captured snapshot and closes only on correlated success', async () => {
    const h = setup()
    h.remove.open(1)

    const pending = h.remove.submit(h.run)
    expect(h.remove.saving.get()).toBe(true)
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(false)

    // Ignored while saving is in flight.
    h.remove.close()
    h.remove.open(2)
    await h.remove.submit(h.run)

    const actionFrames = h.sent.filter((frame) => frame.type === 'action')
    expect(actionFrames).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_BLOCK_DELETE_ACTION,
        data: {
          id: 1,
          expectedTitle: 'General',
          expectedContactCount: 2,
        },
        requestId: expect.any(String),
      },
    ])

    h.reply('unrelated')
    await Promise.resolve()
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.saving.get()).toBe(true)

    h.reply()
    await pending
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.target.get()).toBeNull()
  })

  it('holds the block through the echo of its own deletion and closes on success', async () => {
    const h = setup()
    h.remove.open(1)
    const captured = h.remove.target.get()

    const pending = h.remove.submit(h.run)
    // Own DB_SYNC delete delta arrives before action_success.
    ingest(h.page, {
      lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] } },
    })
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toBe(captured)

    h.reply()
    await pending
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.notice.get()).toBeNull()
  })

  it('watches the block again after a refusal: gone during the request reads deleted', async () => {
    const h = setup()
    h.remove.open(1)

    const pending = h.remove.submit(h.run)
    ingest(h.page, {
      lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] } },
    })
    expect(h.remove.notice.get()).toBeNull()
    h.reply(undefined, false)
    await pending

    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_CONTACTS_BLOCK_DELETE_COPY.deleted,
    })
    expect(h.remove.submitAvailable.get()).toBe(false)
  })

  it('retains a refusal without closing and retries only on explicit submit', async () => {
    const h = setup()
    h.remove.open(1)
    const captured = h.remove.target.get()

    const pending = h.remove.submit(h.run)
    h.reply(undefined, false)
    await pending

    expect(h.failures).toMatchObject([
      {
        message:
          'The contact block or its contacts changed. Close this window and confirm again.',
      },
    ])
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toBe(captured)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.canSubmit.get()).toBe(true)
    expect(h.sent.filter((frame) => frame.type === 'action')).toHaveLength(1)

    const retry = h.remove.submit(h.run)
    h.reply()
    await retry
    expect(h.remove.openState.get()).toBe(false)
  })

  it.each(['scope', 'departure', 'dispose'])(
    'resets state and invalidates an in-flight attempt on %s',
    async (change) => {
      const h = setup()
      h.remove.open(1)
      const pending = h.remove.submit(h.run)
      const oldId = String(h.sent.at(-1)?.requestId)

      if (change === 'scope') h.scopes.openPage(HilosPages.CONTACTS)
      if (change === 'departure') h.scopes.dropPage()
      if (change === 'dispose') h.remove.dispose()

      expect(h.remove.openState.get()).toBe(false)
      expect(h.remove.saving.get()).toBe(false)
      expect(h.remove.target.get()).toBeNull()

      h.reply(oldId)
      await pending
      expect(h.remove.openState.get()).toBe(false)
    },
  )

  it.each([true, false])(
    'ignores a late old reply (%s) during a replacement submit',
    async (success) => {
      const h = setup()
      h.remove.open(1)
      const old = h.remove.submit(h.run)
      const oldId = String(h.sent.at(-1)?.requestId)

      h.remove.dispose()
      h.remove.dispose()
      h.remove.start()
      h.remove.start()

      h.remove.open(2)
      const fresh = h.remove.submit(h.run)
      const freshId = String(h.sent.at(-1)?.requestId)

      h.reply(oldId, success)
      await old
      expect(h.remove.openState.get()).toBe(true)
      expect(h.remove.target.get()?.id).toBe(2)
      expect(h.remove.saving.get()).toBe(true)

      h.reply(freshId)
      await fresh
      expect(h.remove.openState.get()).toBe(false)
      expect(h.remove.saving.get()).toBe(false)
    },
  )

  it('releases saving and keeps the modal open if dispatch throws synchronously', async () => {
    const h = setup()
    h.remove.open(1)
    vi.spyOn(h.actions, 'dispatch').mockImplementation(() => {
      throw new Error('Dispatch failed')
    })

    await expect(h.remove.submit(h.run)).rejects.toThrow('Dispatch failed')
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(true)
  })

  it('proves request, reply and refused frames from its wire contract sample', async () => {
    await readWireContract('action/hilos_contacts_block_delete.json').prove({
      request: async (contractCase) => {
        const h = setup()
        h.remove.open(1)
        const pending = h.remove.submit(h.run)
        contractCase.expectSent(h.rawSent.at(-1) ?? '')
        h.remove.dispose()
        h.reply('1')
        await pending
      },
      reply: async (contractCase) => {
        const h = setup()
        h.remove.open(1)
        const pending = h.remove.submit(h.run)
        h.receive(contractCase.text)
        await pending
        expect(h.remove.openState.get()).toBe(false)
        expect(h.results).toEqual([
          { message: 'Block "General" deleted.', reply: undefined },
        ])
      },
      refused: async (contractCase) => {
        const h = setup()
        h.remove.open(1)
        const pending = h.remove.submit(h.run)
        h.receive(contractCase.text)
        await pending
        expect(h.remove.openState.get()).toBe(true)
        expect(h.remove.saving.get()).toBe(false)
        expect(h.failures).toHaveLength(1)
        expect(h.failures[0]).toBeInstanceOf(ActionError)
        expect(h.failures[0]).toMatchObject({
          action: HILOS_CONTACTS_BLOCK_DELETE_ACTION,
          outcome: 'fail',
          message:
            'The contact block or its contacts changed. Close this window and confirm again.',
        })
      },
    })
  })
})
