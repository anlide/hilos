import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  createHilosContactDelete,
  createHilosContactsAdmin,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACT_DELETE_COPY,
  HILOS_CONTACTS_CONTACT_DELETE_ACTION,
} from '../../../src/admin/contacts/index.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionResult,
} from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ingest } from '../../../src/state/normalizer.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
})

function blockFields(overrides: Record<string, unknown> = {}): {
  id: number
  [key: string]: unknown
} {
  return {
    id: 1,
    title: 'General',
    description: 'Direct lines for the team.',
    position: 1,
    ...overrides,
  }
}

function contactFields(overrides: Record<string, unknown> = {}): {
  id: number
  [key: string]: unknown
} {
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

function setup() {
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
  const context = { scopes, actions }
  const state = createHilosContactsAdmin(context)
  const remove = createHilosContactDelete(context, state)

  const seed = (
    blocks: Array<Record<string, unknown>> = [
      blockFields({ id: 1, title: 'General', position: 1 }),
      blockFields({ id: 2, title: 'Project', description: null, position: 2 }),
    ],
    contacts: Array<Record<string, unknown>> = [
      contactFields({
        id: 1,
        blockId: 1,
        type: 'email',
        typeLabel: 'Email',
        label: 'Support',
        value: 'support@example.com',
        position: 1,
        visible: true,
      }),
      contactFields({
        id: 2,
        blockId: 2,
        type: 'github',
        typeLabel: 'GitHub',
        label: null,
        value: 'hilos-dev/hilos',
        icon: 'bi-github',
        href: 'https://github.com/hilos-dev/hilos',
        position: 1,
        visible: true,
      }),
    ],
  ) => {
    const active = scopes.page()!
    ingest(active, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Reach out directly.' },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: blocks.map((block) => ({
            itemKey: Number(block.id),
            slots: { [CONTACT_BLOCKS_SLOT]: block },
          })),
        },
        [HILOS_ADMIN_CONTACTS_LIST]: {
          items: contacts.map((contact) => ({
            itemKey: Number(contact.id),
            slots: { [CONTACTS_SLOT]: contact },
          })),
        },
      },
    })
  }

  const results: ActionResult[] = []
  const failures: unknown[] = []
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
  seed()
  remove.start()
  cleanups.push(() => {
    remove.dispose()
    connection.close()
  })

  return {
    page,
    scopes,
    actions,
    connection,
    state,
    remove,
    seed,
    run,
    results,
    failures,
    sent,
    rawSent,
    emitMessage(text: string) {
      listeners.get('message')?.({ data: text })
    },
    reply(
      requestId = String(sent.at(-1)?.requestId),
      success = true,
      reason = 'This contact no longer exists.',
    ) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACTS_CONTACT_DELETE_ACTION,
            requestId,
            ...(success ? { message: 'Contact deleted.' } : { reason }),
          },
        }),
      })
    },
  }
}

describe('createHilosContactDelete', () => {
  it('exports the approved action name and confirmation copy', () => {
    expect(HILOS_CONTACTS_CONTACT_DELETE_ACTION).toBe(
      'hilos_contacts_contact_delete',
    )
    expect(HILOS_CONTACT_DELETE_COPY).toMatchObject({
      open: 'Delete contact',
      title: 'Delete contact',
      confirm: 'Delete',
      cancel: 'Cancel',
      refusalTitle: "Couldn't delete the contact",
      deleted: 'This contact no longer exists.',
      changed: 'This contact changed. Close this window and confirm again.',
    })
    expect(HILOS_CONTACT_DELETE_COPY.openFor('Support')).toBe(
      'Delete contact Support',
    )
    expect(HILOS_CONTACT_DELETE_COPY.body('General')).toBe(
      'This permanently removes the contact from General.',
    )
  })

  it('captures a contact snapshot for labeled and unlabeled contacts and closes without sending', () => {
    const h = setup()

    h.remove.open(1)
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toEqual({
      id: 1,
      blockId: 1,
      blockTitle: 'General',
      type: 'email',
      typeLabel: 'Email',
      label: 'Support',
      value: 'support@example.com',
      displayText: 'Support',
    })
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(true)
    expect(h.remove.notice.get()).toBeNull()

    h.remove.close()
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.target.get()).toBeNull()
    expect(h.remove.notice.get()).toBeNull()
    expect(h.sent).toEqual([])

    h.remove.open(2)
    expect(h.remove.target.get()).toEqual({
      id: 2,
      blockId: 2,
      blockTitle: 'Project',
      type: 'github',
      typeLabel: 'GitHub',
      label: null,
      value: 'hilos-dev/hilos',
      displayText: 'hilos-dev/hilos',
    })
  })

  it('does not open when loading, on another page, or for missing or invalid contact ids', async () => {
    const h = setup()

    for (const badId of [0, -1, 1.5, 999]) {
      h.remove.open(badId)
      expect(h.remove.openState.get()).toBe(false)
    }

    h.scopes.openPage(HilosPages.CONTACTS)
    expect(h.state.get().loading).toBe(true)
    h.remove.open(1)
    expect(h.remove.openState.get()).toBe(false)

    h.scopes.openPage(HilosPages.DASHBOARD)
    h.remove.open(1)
    expect(h.remove.openState.get()).toBe(false)
    await h.remove.submit(h.run)
    expect(h.run).not.toHaveBeenCalled()
  })

  it('allows deletion when only position, visible, or block title change while open', () => {
    const h = setup()
    h.remove.open(1)
    const captured = h.remove.target.get()

    ingest(h.page, {
      entities: {
        [CONTACTS_SLOT]: {
          id: 1,
          position: 5,
          visible: false,
        },
        [CONTACT_BLOCKS_SLOT]: {
          id: 1,
          title: 'Renamed block',
        },
      },
    })

    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.target.get()).toBe(captured)
    expect(h.remove.target.get()?.blockTitle).toBe('General')
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(true)
  })

  it.each([
    { field: 'blockId', patch: { blockId: 2 } },
    { field: 'type', patch: { type: 'phone', typeLabel: 'Phone' } },
    { field: 'label', patch: { label: 'Help desk' } },
    { field: 'value', patch: { value: 'help@example.com' } },
  ])(
    'marks a conflict and disables submit when $field changes while idle',
    async ({ patch }) => {
      const h = setup()
      h.remove.open(1)
      const captured = h.remove.target.get()

      ingest(h.page, {
        entities: {
          [CONTACTS_SLOT]: {
            id: 1,
            ...patch,
          },
        },
      })

      expect(h.remove.notice.get()).toEqual({
        kind: 'conflict',
        text: HILOS_CONTACT_DELETE_COPY.changed,
      })
      expect(h.remove.target.get()).toBe(captured)
      expect(h.remove.submitAvailable.get()).toBe(false)
      expect(h.remove.canSubmit.get()).toBe(false)

      await h.remove.submit(h.run)
      expect(h.run).not.toHaveBeenCalled()

      // Reverting the field keeps the conflict until the confirmation is reopened.
      ingest(h.page, {
        entities: {
          [CONTACTS_SLOT]: contactFields({ id: 1 }),
        },
      })
      expect(h.remove.submitAvailable.get()).toBe(false)

      h.remove.close()
      h.remove.open(1)
      expect(h.remove.notice.get()).toBeNull()
      expect(h.remove.canSubmit.get()).toBe(true)
    },
  )

  it('marks deleted and disables submit when another admin deletes the contact while idle', async () => {
    const h = setup()
    h.remove.open(1)
    const captured = h.remove.target.get()

    ingest(h.page, {
      lists: {
        [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [1] },
      },
    })

    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toBe(captured)
    expect(h.remove.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_CONTACT_DELETE_COPY.deleted,
    })
    expect(h.remove.submitAvailable.get()).toBe(false)
    expect(h.remove.canSubmit.get()).toBe(false)

    await h.remove.submit(h.run)
    expect(h.run).not.toHaveBeenCalled()
  })

  it('locks synchronously, suppresses false deleted on own delta while saving, and closes on action_success', async () => {
    const h = setup()
    h.remove.open(1)

    const pending = h.remove.submit(h.run)
    expect(h.remove.saving.get()).toBe(true)
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.canSubmit.get()).toBe(false)

    // Blocked while saving: close, open, and duplicate submit do nothing.
    h.remove.close()
    h.remove.open(2)
    await h.remove.submit(h.run)
    expect(h.sent).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_CONTACT_DELETE_ACTION,
        data: { id: 1 },
        requestId: expect.any(String),
      },
    ])
    // No optimistic removal from state.
    expect(h.state.get().blocks[0]!.contacts.map((c) => c.id)).toEqual([1])

    // Own DB_SYNC delete delta arrives before action_success.
    ingest(h.page, {
      lists: {
        [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [1] },
      },
    })
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.submitAvailable.get()).toBe(true)
    expect(h.remove.openState.get()).toBe(true)

    // Unrelated reply does not settle our request.
    h.reply('unrelated')
    await Promise.resolve()
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.saving.get()).toBe(true)

    h.reply()
    await pending
    expect(h.remove.openState.get()).toBe(false)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.target.get()).toBeNull()
    expect(h.remove.notice.get()).toBeNull()
    expect(h.results).toEqual([{ message: 'Contact deleted.' }])
  })

  it('re-observes live state in finally after server refusal', async () => {
    const h = setup()

    // Case 1: contact remains intact after refusal -> retryable.
    h.remove.open(1)
    const captured = h.remove.target.get()
    const firstAttempt = h.remove.submit(h.run)
    h.reply(undefined, false, 'Temporary storage failure.')
    await firstAttempt
    expect(h.failures).toMatchObject([
      { message: 'Temporary storage failure.' },
    ])
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.target.get()).toBe(captured)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.notice.get()).toBeNull()
    expect(h.remove.canSubmit.get()).toBe(true)

    // Case 2: contact disappears while request is in flight -> refusal reveals deleted notice.
    const secondAttempt = h.remove.submit(h.run)
    ingest(h.page, {
      lists: {
        [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [1] },
      },
    })
    expect(h.remove.notice.get()).toBeNull()
    h.reply(undefined, false, 'This contact no longer exists.')
    await secondAttempt
    expect(h.remove.openState.get()).toBe(true)
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_CONTACT_DELETE_COPY.deleted,
    })
    expect(h.remove.submitAvailable.get()).toBe(false)

    // Case 3: contact edited while request is in flight -> refusal reveals conflict notice.
    h.remove.close()
    h.remove.open(2)
    const thirdAttempt = h.remove.submit(h.run)
    ingest(h.page, {
      entities: {
        [CONTACTS_SLOT]: {
          id: 2,
          value: 'hilos-dev/hilos-v2',
        },
      },
    })
    expect(h.remove.notice.get()).toBeNull()
    h.reply(undefined, false, 'Temporary storage failure.')
    await thirdAttempt
    expect(h.remove.saving.get()).toBe(false)
    expect(h.remove.notice.get()).toEqual({
      kind: 'conflict',
      text: HILOS_CONTACT_DELETE_COPY.changed,
    })
    expect(h.remove.submitAvailable.get()).toBe(false)
  })

  it.each(['scope', 'departure', 'dispose'])(
    'resets an open attempt on %s and ignores its late reply',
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

      h.reply(oldId, true)
      await pending
      expect(h.remove.openState.get()).toBe(false)
    },
  )

  it.each([true, false])(
    'ignores a late old reply (%s) during a replacement confirmation',
    async (oldSuccess) => {
      const h = setup()
      h.remove.open(1)
      const oldAttempt = h.remove.submit(h.run)
      const oldId = String(h.sent.at(-1)?.requestId)

      h.remove.dispose()
      h.remove.start()
      h.remove.start()
      h.remove.open(2)
      const freshAttempt = h.remove.submit(h.run)
      const freshId = String(h.sent.at(-1)?.requestId)

      h.reply(oldId, oldSuccess)
      await oldAttempt
      expect(h.remove.openState.get()).toBe(true)
      expect(h.remove.target.get()?.id).toBe(2)
      expect(h.remove.saving.get()).toBe(true)

      h.reply(freshId, true)
      await freshAttempt
      expect(h.remove.openState.get()).toBe(false)
      expect(h.remove.saving.get()).toBe(false)
    },
  )

  it('releases saving and observes state if dispatch throws', async () => {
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

  it('matches every case of its wire contract sample', async () => {
    const submitForSample = () => {
      const h = setup()
      h.remove.open(1)

      let capturedRequestId = ''
      let settled!: Promise<{ result?: ActionResult; error?: unknown }>
      const submitPromise = h.remove.submit(async (handle) => {
        capturedRequestId = handle.requestId
        settled = handle.done.then(
          (result) => ({ result }),
          (error: unknown) => ({ error }),
        )
        const outcome = await settled
        return outcome.error === undefined
      })
      const sentText = h.rawSent.at(-1)!

      return { h, capturedRequestId, sentText, settled, submitPromise }
    }

    const answer = (
      contractCase: WireContractCase,
      outcome: 'success' | 'fail',
    ) => {
      const { h, capturedRequestId, sentText, settled, submitPromise } =
        submitForSample()
      try {
        const parsed = JSON.parse(sentText) as { action: string }
        const data = contractCase.frame.data as WireJsonObject
        expect(data.action).toBe(parsed.action)
        expect(data.requestId).toBe(capturedRequestId)
        expect(contractCase.frame.requestId).toBe(capturedRequestId)
        expect(contractCase.frame.outcome).toBe(outcome)

        h.emitMessage(contractCase.text)

        return { parsed, settled, submitPromise, remove: h.remove }
      } finally {
        h.connection.close()
      }
    }

    await readWireContract('action/hilos_contacts_contact_delete.json').prove({
      request: async (contractCase) => {
        const { h, sentText, settled, submitPromise } = submitForSample()
        try {
          contractCase.expectSent(sentText)
        } finally {
          h.connection.close()
        }
        await submitPromise
        expect(await settled).toMatchObject({
          error: expect.any(ActionError),
        })
      },
      reply: async (contractCase) => {
        const { settled, submitPromise, remove } = answer(
          contractCase,
          'success',
        )
        await submitPromise
        expect(await settled).toEqual({
          result: { message: 'Contact deleted.', reply: undefined },
        })
        expect(remove.openState.get()).toBe(false)
      },
      refused: async (contractCase) => {
        const { settled, submitPromise, remove, parsed } = answer(
          contractCase,
          'fail',
        )
        await submitPromise
        const outcome = await settled
        expect(outcome.error).toBeInstanceOf(ActionError)
        expect(outcome.error).toMatchObject({
          action: parsed.action,
          outcome: 'fail',
          message: 'This contact no longer exists.',
        })
        expect(remove.openState.get()).toBe(true)
      },
    })
  })
})
