import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  createHilosContactAdd,
  HILOS_CONTACT_ADD_ACTION,
  HILOS_CONTACT_ADD_COPY,
  type HilosAdminContactBlock,
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
  type HilosContactTypeOption,
} from '../../../src/admin/contacts/index.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import {
  ActionError,
  ActionLifecycle,
} from '../../../src/connection/actionLifecycle.js'
import { createHilosConnection } from '../../../src/connection/createHilosConnection.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import { createModalController } from '../../../src/primitives/modal.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal } from '../../../src/state/signal.js'
import { Socket } from '../../status/fixtures.js'
import { turnThePage } from '../../routing/turnThePage.js'
import { readWireContract } from '../../wireContract/wireContract.js'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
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

function setup(initialState: HilosAdminContactsState = makeState()) {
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
  const state = createSignal<HilosAdminContactsState>(initialState)
  const context: HilosContactsAdminContext = { scopes, actions }
  const add = createHilosContactAdd(context, state)
  const failures: unknown[] = []
  const run: HilosActionRun = vi.fn(async (handle) => {
    try {
      await handle.done
      return true
    } catch (error) {
      failures.push(error)
      return false
    }
  })
  connection.connect()
  listeners.get('open')?.({})
  add.start()
  cleanups.push(() => {
    add.dispose()
    connection.close()
  })

  return {
    add,
    actions,
    scopes,
    state,
    run,
    failures,
    sent,
    reply(
      requestId = String(sent.at(-1)?.requestId),
      success = true,
      reason = 'Enter a valid email address.',
    ) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACT_ADD_ACTION,
            ...(success ? { message: 'Contact added.' } : { reason }),
          },
        }),
      })
    },
  }
}

describe('createHilosContactAdd', () => {
  it('shares the approved action name and form words', () => {
    expect(HILOS_CONTACT_ADD_ACTION).toBe('hilos_contact_add')
    expect(HILOS_CONTACT_ADD_COPY).toMatchObject({
      title: 'Add contact',
      submitLabel: 'Add contact',
      cancelLabel: 'Cancel',
      detailsTitle: "Couldn't add the contact",
      labelHint:
        'Optional. If left empty, the value itself is shown as the link.',
      deletedBlockLabel: 'Deleted block',
    })
  })

  it('opens only on loaded /hilos/contacts over a live block and defaults to the first contact type', () => {
    const h = setup()
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.selectedBlockExists.get()).toBe(false)

    h.scopes.dropPage()
    h.add.open(1)
    expect(h.add.openState.get()).toBe(false)

    h.scopes.openPage(HilosPages.DASHBOARD)
    h.add.open(1)
    expect(h.add.openState.get()).toBe(false)

    h.scopes.openPage(HilosPages.CONTACTS)
    h.state.set(makeState({ loading: true }))
    h.add.open(1)
    expect(h.add.openState.get()).toBe(false)

    h.state.set(makeState())
    h.add.open(999)
    expect(h.add.openState.get()).toBe(false)

    h.add.open(2)
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.draft.get()).toEqual({
      blockId: 2,
      type: 'email',
      label: '',
      value: '',
    })
    expect(h.add.selectedType.get()).toEqual(CONTACT_TYPES[0])
    expect(h.add.selectedBlockExists.get()).toBe(true)
    expect(h.add.dirty.get()).toBe(false)
    expect(h.add.submitAvailable.get()).toBe(false)
    expect(h.add.canSubmit.get()).toBe(false)
  })

  it('falls back to email type when contactTypes is empty and updates selectedType on type changes', () => {
    const h = setup(makeState({ contactTypes: [] }))
    h.add.open(1)
    expect(h.add.draft.get().type).toBe('email')
    expect(h.add.selectedType.get()).toBeNull()

    h.state.set(makeState({ contactTypes: CONTACT_TYPES }))
    expect(h.add.selectedType.get()).toEqual(CONTACT_TYPES[0])

    h.add.setType('github')
    expect(h.add.selectedType.get()).toEqual(CONTACT_TYPES[2])
    expect(h.add.dirty.get()).toBe(true)

    h.add.setType('email')
    expect(h.add.selectedType.get()).toEqual(CONTACT_TYPES[0])
    expect(h.add.dirty.get()).toBe(false)
  })

  it('tracks dirty across every field and skips client format validation while rejecting blank values', async () => {
    const h = setup()
    h.add.setValue('ignored while closed')
    expect(h.add.draft.get().value).toBe('')

    h.add.open(1)
    h.add.setLabel('Support')
    expect(h.add.dirty.get()).toBe(true)
    expect(h.add.submitAvailable.get()).toBe(false)
    h.add.setLabel('')
    expect(h.add.dirty.get()).toBe(false)

    h.add.setBlockId(2)
    expect(h.add.dirty.get()).toBe(true)
    h.add.setBlockId(1)
    expect(h.add.dirty.get()).toBe(false)

    for (const blank of ['', '   ', '\t\n']) {
      h.add.setValue(blank)
      expect(h.add.dirty.get()).toBe(blank !== '')
      expect(h.add.submitAvailable.get()).toBe(false)
      expect(h.add.canSubmit.get()).toBe(false)
      await h.add.submit(h.run)
    }
    expect(h.run).not.toHaveBeenCalled()
    expect(h.sent).toEqual([])

    // Any non-blank value is submittable so the server owns format validation.
    h.add.setValue('not-an-email')
    expect(h.add.submitAvailable.get()).toBe(true)
    expect(h.add.canSubmit.get()).toBe(true)
  })

  it('keeps the draft open when the selected block is deleted and unlocks submit after picking another live block', async () => {
    const h = setup()
    h.add.open(1)
    h.add.setType('github')
    h.add.setLabel('Main repo')
    h.add.setValue('hilos-dev/hilos')
    expect(h.add.selectedBlockExists.get()).toBe(true)
    expect(h.add.submitAvailable.get()).toBe(true)

    // Another administrator deletes block 1 while the modal stays open.
    h.state.set(makeState({ blocks: [makeBlock(2, 'Project')] }))
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.draft.get()).toEqual({
      blockId: 1,
      type: 'github',
      label: 'Main repo',
      value: 'hilos-dev/hilos',
    })
    expect(h.add.selectedBlockExists.get()).toBe(false)
    expect(h.add.submitAvailable.get()).toBe(false)
    expect(h.add.canSubmit.get()).toBe(false)

    await h.add.submit(h.run)
    expect(h.sent).toEqual([])

    // Selecting a remaining live block re-enables submission without losing any typed input.
    h.add.setBlockId(2)
    expect(h.add.selectedBlockExists.get()).toBe(true)
    expect(h.add.submitAvailable.get()).toBe(true)
    expect(h.add.canSubmit.get()).toBe(true)
    const pending = h.add.submit(h.run)
    expect(h.sent[0]!.data).toEqual({
      blockId: 2,
      type: 'github',
      label: 'Main repo',
      value: 'hilos-dev/hilos',
    })
    h.reply()
    await pending
    expect(h.add.openState.get()).toBe(false)
  })

  it('sends raw input with null label when empty, locks while saving, and closes only on matching success', async () => {
    const h = setup()
    h.add.open(1)
    h.add.setType('phone')
    h.add.setValue('  +1 555 123 4567  ')
    const pending = h.add.submit(h.run)

    expect(h.sent).toEqual([
      {
        type: 'action',
        action: 'hilos_contact_add',
        data: {
          blockId: 1,
          type: 'phone',
          label: null,
          value: '  +1 555 123 4567  ',
        },
        requestId: expect.any(String),
      },
    ])
    expect(h.add.saving.get()).toBe(true)
    expect(h.add.submitAvailable.get()).toBe(true)
    expect(h.add.canSubmit.get()).toBe(false)

    // Edits, reopen and duplicate submits are blocked while saving.
    h.add.setValue('changed')
    h.add.setLabel('changed')
    h.add.setType('email')
    h.add.setBlockId(2)
    h.add.open(2)
    await h.add.submit(h.run)
    expect(h.sent).toHaveLength(1)
    expect(h.add.draft.get().value).toBe('  +1 555 123 4567  ')

    h.reply('unrelated-request')
    await Promise.resolve()
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.saving.get()).toBe(true)

    h.reply()
    await pending
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.saving.get()).toBe(false)
    expect(h.add.dirty.get()).toBe(false)
  })

  it('keeps the modal open with its draft and selected type intact on server refusal', async () => {
    const h = setup()
    h.add.open(2)
    h.add.setType('email')
    h.add.setLabel('Support')
    h.add.setValue('not-an-email')

    const pending = h.add.submit(h.run)
    h.reply(undefined, false, 'Enter a valid email address.')
    await pending

    expect(h.failures).toMatchObject([
      { message: 'Enter a valid email address.' },
    ])
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.saving.get()).toBe(false)
    expect(h.add.draft.get()).toEqual({
      blockId: 2,
      type: 'email',
      label: 'Support',
      value: 'not-an-email',
    })
    expect(h.add.selectedType.get()).toEqual(CONTACT_TYPES[0])
    expect(h.add.canSubmit.get()).toBe(true)

    h.add.setValue('support@example.com')
    const retry = h.add.submit(h.run)
    h.reply()
    await retry
    expect(h.add.openState.get()).toBe(false)
  })

  it('resets on page scope change and isolates stale replies with generation counters', async () => {
    const h = setup()
    h.add.open(1)
    h.add.setValue('old@example.com')
    const oldAttempt = h.add.submit(h.run)
    const oldRequestId = String(h.sent[0]!.requestId)

    // Re-opening /hilos/contacts (new page scope) resets and invalidates the pending attempt.
    h.scopes.openPage(HilosPages.CONTACTS)
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.saving.get()).toBe(false)

    h.add.open(2)
    h.add.setType('github')
    h.add.setValue('octocat')
    const freshAttempt = h.add.submit(h.run)

    // Stale success from the previous scope must neither close nor clear saving on the fresh attempt.
    h.reply(oldRequestId, true)
    await oldAttempt
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.saving.get()).toBe(true)
    expect(h.add.draft.get()).toEqual({
      blockId: 2,
      type: 'github',
      label: '',
      value: 'octocat',
    })

    h.reply()
    await freshAttempt
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.saving.get()).toBe(false)
  })

  it('keeps start and dispose idempotent and ignores replies arriving after dispose', async () => {
    const h = setup()
    h.add.open(1)
    h.add.setValue('first@example.com')
    h.add.start()
    h.add.start()
    expect(h.add.draft.get().value).toBe('first@example.com')

    const oldAttempt = h.add.submit(h.run)
    const oldRequestId = String(h.sent[0]!.requestId)
    h.add.dispose()
    h.add.dispose()
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.saving.get()).toBe(false)

    h.add.start()
    h.add.open(2)
    h.add.setValue('second@example.com')
    h.reply(oldRequestId, true)
    await oldAttempt
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.draft.get().value).toBe('second@example.com')
    expect(h.add.saving.get()).toBe(false)
  })

  it('closes on a page turn with its save in flight; the late replies touch only the runner', async () => {
    const h = setup()
    const modal = createModalController({
      busy: () => h.add.saving.get(),
      onClose: () => h.add.close(),
    })
    const reopen = (blockId: number, value: string) => {
      h.add.open(blockId)
      modal.reset()
      h.add.setValue(value)
    }

    reopen(1, 'first@example.com')
    const first = h.add.submit(h.run)
    const firstId = String(h.sent[0]!.requestId)
    turnThePage('session')
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.saving.get()).toBe(false)
    reopen(2, 'next@example.com')
    h.reply(firstId, true)
    await first
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.draft.get()).toMatchObject({
      blockId: 2,
      value: 'next@example.com',
    })
    expect(h.add.saving.get()).toBe(false)

    const second = h.add.submit(h.run)
    const secondId = String(h.sent[1]!.requestId)
    turnThePage('leave')
    expect(h.add.openState.get()).toBe(false)
    reopen(1, 'third@example.com')
    h.reply(secondId, false, 'Enter a valid email address.')
    await second
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.draft.get()).toMatchObject({
      blockId: 1,
      value: 'third@example.com',
    })
    expect(h.add.saving.get()).toBe(false)
    // The refusal reaches the view's runner, which owns its toast.
    expect(h.failures).toEqual([
      expect.objectContaining({ message: 'Enter a valid email address.' }),
    ])
    modal.release()
  })

  it('sends the add request and settles saved and refused answers from its wire contract sample', async () => {
    const startWireAdd = (value: string) => {
      const socket = new Socket()
      const { connection, actions } = createHilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
      })
      const scopes = new ScopeManager()
      scopes.openPage(HilosPages.CONTACTS)
      const state = createSignal<HilosAdminContactsState>(makeState())
      const add = createHilosContactAdd({ scopes, actions }, state)
      add.start()
      connection.connect()
      socket.emit('open')
      add.open(1)
      add.setType('email')
      add.setLabel('Support')
      add.setValue(value)

      let capturedHandle: ReturnType<ActionLifecycle['dispatch']> | null = null
      const submitPromise = add.submit(async (handle) => {
        capturedHandle = handle
        try {
          await handle.done
          return true
        } catch {
          return false
        }
      })

      return {
        connection,
        socket,
        add,
        handle: capturedHandle!,
        submitPromise,
      }
    }

    await readWireContract('action/hilos_contact_add.json').prove({
      request: async (contractCase) => {
        const { connection, socket, add, handle, submitPromise } = startWireAdd(
          'support@example.com',
        )
        try {
          contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
        } finally {
          connection.close()
          await expect(handle.done).rejects.toBeInstanceOf(ActionError)
          await submitPromise
          add.dispose()
        }
      },
      saved: async (contractCase) => {
        const { connection, socket, add, handle, submitPromise } = startWireAdd(
          'support@example.com',
        )
        try {
          socket.emit('message', { data: contractCase.text })
          await expect(handle.done).resolves.toEqual({
            message: 'Contact added.',
            reply: undefined,
          })
          await submitPromise
          expect(add.openState.get()).toBe(false)
        } finally {
          add.dispose()
          connection.close()
        }
      },
      refused: async (contractCase) => {
        const { connection, socket, add, handle, submitPromise } =
          startWireAdd('not-an-email')
        try {
          socket.emit('message', { data: contractCase.text })
          await expect(handle.done).rejects.toBeInstanceOf(ActionError)
          await expect(handle.done).rejects.toMatchObject({
            action: 'hilos_contact_add',
            outcome: 'fail',
            message: 'Enter a valid email address.',
          })
          await submitPromise
          expect(add.openState.get()).toBe(true)
          expect(add.draft.get().value).toBe('not-an-email')
        } finally {
          add.dispose()
          connection.close()
        }
      },
    })
  })
})
