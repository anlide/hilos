import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  createHilosContactsBlockAdd,
  HILOS_CONTACTS_BLOCK_ADD_ACTION,
  HILOS_CONTACTS_BLOCK_ADD_COPY,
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
import { createModalController } from '../../../src/primitives/modal.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal } from '../../../src/state/signal.js'
import { turnThePage } from '../../routing/turnThePage.js'
import { readWireContract } from '../../wireContract/wireContract.js'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
})

/** Only the socket and loading state are scripted; actions await real parsed replies. */
function setup() {
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const sentRaw: string[] = []
  const sent: Array<Record<string, unknown>> = []
  const socket: WebSocketLike = {
    send: (text) => {
      const serialized = String(text)
      sentRaw.push(serialized)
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
  scopes.openPage(HilosPages.CONTACTS)
  const loading = createSignal(false)
  const context: HilosContactsAdminContext = { scopes, actions }
  const add = createHilosContactsBlockAdd(context, loading)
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
    loading,
    run,
    failures,
    sent,
    sentRaw,
    deliverRaw(text: string) {
      listeners.get('message')?.({ data: text })
    },
    reply(requestId = String(sent.at(-1)?.requestId), success = true) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: 'hilos_contacts_block_add',
            ...(success
              ? { message: 'Contact block added.' }
              : { reason: 'Block title cannot be empty.' }),
          },
        }),
      })
    },
  }
}

describe('createHilosContactsBlockAdd', () => {
  it('shares the approved action name and form copy', () => {
    expect(HILOS_CONTACTS_BLOCK_ADD_ACTION).toBe('hilos_contacts_block_add')
    expect(HILOS_CONTACTS_BLOCK_ADD_COPY).toEqual({
      open: 'Add block',
      title: 'Add block',
      titleLabel: 'Title',
      descriptionLabel: 'Description',
      descriptionHint: 'Optional single line shown under the heading.',
      save: 'Save',
      cancel: 'Cancel',
      refusalTitle: "Couldn't add the block",
    })
  })

  it('opens only over a loaded Contacts admin page scope', () => {
    const h = setup()
    expect(h.add.openState.get()).toBe(false)
    h.scopes.dropPage()
    h.add.open()
    expect(h.add.openState.get()).toBe(false)
    h.scopes.openPage(HilosPages.PUBLIC_CONTACTS)
    h.add.open()
    expect(h.add.openState.get()).toBe(false)
    h.scopes.openPage(HilosPages.CONTACTS)
    h.loading.set(true)
    h.add.open()
    expect(h.add.openState.get()).toBe(false)
    h.loading.set(false)
    h.add.open()
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.title.get()).toBe('')
    expect(h.add.description.get()).toBe('')
    expect(h.add.dirty.get()).toBe(false)
  })

  it('keeps empty and whitespace titles unsendable while tracking dirty across both fields', async () => {
    const h = setup()
    h.add.setTitle('Closed title')
    h.add.setDescription('Closed line')
    expect(h.add.title.get()).toBe('')
    expect(h.add.description.get()).toBe('')

    h.add.open()
    h.add.setDescription('Optional note')
    expect(h.add.dirty.get()).toBe(true)
    expect(h.add.submitAvailable.get()).toBe(false)
    expect(h.add.canSubmit.get()).toBe(false)
    await h.add.submit(h.run)

    for (const rawTitle of ['', ' ', '\n\t  ']) {
      h.add.open()
      h.add.setTitle(rawTitle)
      expect(h.add.title.get()).toBe(rawTitle)
      expect(h.add.dirty.get()).toBe(rawTitle !== '')
      expect(h.add.submitAvailable.get()).toBe(false)
      expect(h.add.canSubmit.get()).toBe(false)
      await h.add.submit(h.run)
    }

    expect(h.run).not.toHaveBeenCalled()
    expect(h.sent).toEqual([])

    h.add.setTitle('Support')
    expect(h.add.dirty.get()).toBe(true)
    expect(h.add.submitAvailable.get()).toBe(true)
    expect(h.add.canSubmit.get()).toBe(true)

    h.add.setTitle('')
    expect(h.add.dirty.get()).toBe(false)
    expect(h.add.submitAvailable.get()).toBe(false)
    expect(h.add.canSubmit.get()).toBe(false)
  })

  it('dispatches raw title and description without client trimming and sends null for empty description', async () => {
    const h = setup()
    h.add.open()
    h.add.setTitle('  Support  ')
    h.add.setDescription('  Direct lines for the team.  ')
    const first = h.add.submit(h.run)
    expect(h.sent).toEqual([
      {
        type: 'action',
        action: 'hilos_contacts_block_add',
        data: {
          title: '  Support  ',
          description: '  Direct lines for the team.  ',
        },
        requestId: expect.any(String),
      },
    ])
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.saving.get()).toBe(true)
    h.reply('unrelated-request')
    await Promise.resolve()
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.saving.get()).toBe(true)
    h.reply()
    await first
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.saving.get()).toBe(false)
    expect(h.add.title.get()).toBe('')
    expect(h.add.description.get()).toBe('')
    expect(h.add.dirty.get()).toBe(false)
    expect(h.add.submitAvailable.get()).toBe(false)

    // Empty description maps to null; whitespace-only description passes through raw.
    h.add.open()
    h.add.setTitle('Project')
    const second = h.add.submit(h.run)
    expect(h.sent[1]).toEqual({
      type: 'action',
      action: 'hilos_contacts_block_add',
      data: {
        title: 'Project',
        description: null,
      },
      requestId: expect.any(String),
    })
    h.reply()
    await second
    expect(h.add.openState.get()).toBe(false)
  })

  it('locks repeated submit, input and opening throughout saving', async () => {
    const h = setup()
    h.add.open()
    h.add.setTitle('Original title')
    h.add.setDescription('Original description')
    const pending = h.add.submit(h.run)
    expect(h.add.canSubmit.get()).toBe(false)
    expect(h.add.submitAvailable.get()).toBe(true)
    h.add.open()
    h.add.setTitle('Changed title')
    h.add.setDescription('Changed description')
    await h.add.submit(h.run)
    expect(h.sent).toHaveLength(1)
    expect(h.run).toHaveBeenCalledTimes(1)
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.title.get()).toBe('Original title')
    expect(h.add.description.get()).toBe('Original description')
    h.reply()
    await pending
  })

  it('closes on a page turn with its save in flight; the late replies touch only the runner', async () => {
    const h = setup()
    const modal = createModalController({
      busy: () => h.add.saving.get(),
      onClose: () => h.add.close(),
    })
    const reopen = (title: string) => {
      h.add.open()
      modal.reset()
      h.add.setTitle(title)
    }

    reopen('First')
    const first = h.add.submit(h.run)
    const firstId = String(h.sent[0]!.requestId)
    turnThePage('session')
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.saving.get()).toBe(false)
    reopen('Next')
    h.reply(firstId, true)
    await first
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.title.get()).toBe('Next')
    expect(h.add.saving.get()).toBe(false)

    const second = h.add.submit(h.run)
    const secondId = String(h.sent[1]!.requestId)
    turnThePage('person')
    expect(h.add.openState.get()).toBe(false)
    reopen('Third')
    h.reply(secondId, false)
    await second
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.title.get()).toBe('Third')
    expect(h.add.saving.get()).toBe(false)
    // The refusal reaches the view's runner, which owns its toast.
    expect(h.failures).toMatchObject([
      { message: 'Block title cannot be empty.' },
    ])
    modal.release()
  })

  it('retains both draft fields on refusal and retries only on explicit submit', async () => {
    const h = setup()
    h.add.open()
    h.add.setTitle('  Support  ')
    h.add.setDescription('  Direct line  ')
    const pending = h.add.submit(h.run)
    h.reply(undefined, false)
    await pending
    expect(h.failures).toMatchObject([
      { message: 'Block title cannot be empty.' },
    ])
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.title.get()).toBe('  Support  ')
    expect(h.add.description.get()).toBe('  Direct line  ')
    expect(h.add.saving.get()).toBe(false)
    expect(h.add.canSubmit.get()).toBe(true)
    expect(h.sent).toHaveLength(1)

    const retry = h.add.submit(h.run)
    expect(h.sent).toHaveLength(2)
    h.reply()
    await retry
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.title.get()).toBe('')
    expect(h.add.description.get()).toBe('')
  })

  it('leaves an open draft unsendable while the page returns to loading', async () => {
    const h = setup()
    h.add.open()
    h.add.setTitle('Support')
    h.add.setDescription('Direct lines')
    h.loading.set(true)
    expect(h.add.submitAvailable.get()).toBe(false)
    expect(h.add.canSubmit.get()).toBe(false)
    await h.add.submit(h.run)
    expect(h.sent).toEqual([])
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.title.get()).toBe('Support')
    expect(h.add.description.get()).toBe('Direct lines')
    h.loading.set(false)
    expect(h.add.canSubmit.get()).toBe(true)
  })

  it('discards both drafts on close and starts each opening empty', async () => {
    const h = setup()
    h.add.open()
    h.add.setTitle('Draft title')
    h.add.setDescription('Draft description')
    h.add.close()
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.title.get()).toBe('')
    expect(h.add.description.get()).toBe('')
    expect(h.add.dirty.get()).toBe(false)
    await h.add.submit(h.run)
    expect(h.sent).toEqual([])
    h.add.open()
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.title.get()).toBe('')
    expect(h.add.description.get()).toBe('')
  })

  it.each(['scope', 'departure'] as const)(
    'resets the session on %s change even while saving',
    async (change) => {
      const h = setup()
      h.add.open()
      h.add.setTitle('Old title')
      h.add.setDescription('Old description')
      const pending = h.add.submit(h.run)
      if (change === 'scope') h.scopes.openPage(HilosPages.CONTACTS)
      if (change === 'departure') h.scopes.dropPage()
      expect(h.add.openState.get()).toBe(false)
      expect(h.add.title.get()).toBe('')
      expect(h.add.description.get()).toBe('')
      expect(h.add.dirty.get()).toBe(false)
      expect(h.add.saving.get()).toBe(false)
      expect(h.add.canSubmit.get()).toBe(false)
      h.reply()
      await pending
      expect(h.add.openState.get()).toBe(false)
    },
  )

  it.each([{ success: true }, { success: false }])(
    'ignores an old reply (success=$success) after scope replacement during a new save',
    async ({ success }) => {
      const h = setup()
      h.add.open()
      h.add.setTitle('Old title')
      h.add.setDescription('Old description')
      const old = h.add.submit(h.run)
      const oldId = String(h.sent[0]!.requestId)
      h.scopes.openPage(HilosPages.CONTACTS)
      h.add.open()
      h.add.setTitle('New title')
      h.add.setDescription('New description')
      const fresh = h.add.submit(h.run)
      expect(h.sent[1]!.data).toEqual({
        title: 'New title',
        description: 'New description',
      })
      h.reply(oldId, success)
      await old
      expect(h.add.openState.get()).toBe(true)
      expect(h.add.title.get()).toBe('New title')
      expect(h.add.description.get()).toBe('New description')
      expect(h.add.saving.get()).toBe(true)
      expect(h.add.canSubmit.get()).toBe(false)
      h.reply()
      await fresh
      expect(h.add.openState.get()).toBe(false)
      expect(h.add.saving.get()).toBe(false)
    },
  )

  it('keeps start and dispose idempotent and invalidates a disposed pending attempt', async () => {
    const h = setup()
    h.add.open()
    h.add.setTitle('Old title')
    h.add.setDescription('Old line')
    h.add.start()
    h.add.start()
    expect(h.add.title.get()).toBe('Old title')
    const old = h.add.submit(h.run)
    const oldId = String(h.sent[0]!.requestId)
    h.add.dispose()
    h.add.dispose()
    expect(h.add.openState.get()).toBe(false)
    expect(h.add.saving.get()).toBe(false)
    expect(h.add.title.get()).toBe('')
    expect(h.add.description.get()).toBe('')

    h.add.start()
    h.add.start()
    h.add.open()
    h.add.setTitle('Fresh title')
    h.reply(oldId)
    await old
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.title.get()).toBe('Fresh title')
    expect(h.add.saving.get()).toBe(false)
    expect(h.add.canSubmit.get()).toBe(true)
    h.scopes.openPage(HilosPages.CONTACTS)
    expect(h.add.openState.get()).toBe(false)
  })

  it('releases saving and keeps drafts when dispatch throws', async () => {
    const h = setup()
    h.add.open()
    h.add.setTitle('Draft title')
    h.add.setDescription('Draft line')
    vi.spyOn(h.actions, 'dispatch').mockImplementation(() => {
      throw new Error('Dispatch failed')
    })
    await expect(h.add.submit(h.run)).rejects.toThrow('Dispatch failed')
    expect(h.add.openState.get()).toBe(true)
    expect(h.add.saving.get()).toBe(false)
    expect(h.add.title.get()).toBe('Draft title')
    expect(h.add.description.get()).toBe('Draft line')
    expect(h.add.canSubmit.get()).toBe(true)
  })

  it('proves every case of its wire contract sample', async () => {
    await readWireContract('action/hilos_contacts_block_add.json').prove({
      request: async (contractCase) => {
        const h = setup()
        h.add.open()
        h.add.setTitle('Support')
        h.add.setDescription('Direct lines for the team.')
        const pending = h.add.submit(h.run)
        contractCase.expectSent(h.sentRaw.at(-1)!)
        h.reply()
        await pending
      },
      'request-no-description': async (contractCase) => {
        const h = setup()
        h.add.open()
        h.add.setTitle('Support')
        const pending = h.add.submit(h.run)
        contractCase.expectSent(h.sentRaw.at(-1)!)
        h.reply()
        await pending
      },
      reply: async (contractCase) => {
        const h = setup()
        h.add.open()
        h.add.setTitle('Support')
        h.add.setDescription('Direct lines for the team.')
        let settled: unknown
        const pending = h.add.submit(async (handle) => {
          settled = await handle.done
          return true
        })
        h.deliverRaw(contractCase.text)
        await pending
        expect(settled).toEqual({
          message: 'Contact block added.',
          reply: undefined,
        })
        expect(h.add.openState.get()).toBe(false)
      },
      refused: async (contractCase) => {
        const h = setup()
        h.add.open()
        h.add.setTitle('Support')
        const pending = h.add.submit(h.run)
        h.deliverRaw(contractCase.text)
        await pending
        expect(h.failures).toHaveLength(1)
        expect(h.failures[0]).toBeInstanceOf(ActionError)
        expect(h.failures[0]).toMatchObject({
          action: 'hilos_contacts_block_add',
          outcome: 'fail',
          message: 'Block title cannot be empty.',
        })
        expect(h.add.openState.get()).toBe(true)
        expect(h.add.title.get()).toBe('Support')
      },
    })
  })
})
