import { afterEach, describe, expect, it, vi } from 'vitest'

import {
  createHilosContactsAdmin,
  createHilosContactsIntroLineEdit,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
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
import { bindAdminAccess } from '../../../src/session/adminAccess.js'
import { USER_ENTITY_TYPE } from '../../../src/state/entity.js'
import { ingest } from '../../../src/state/normalizer.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'

const cleanups: Array<() => void> = []

afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
})

function setup(initial = '') {
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const sent: string[] = []
  const socket: WebSocketLike = {
    send: (text) => sent.push(String(text)),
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
  const grantAdmin = (admin: boolean) =>
    scopes.session.entities.upsert(user, { admin })
  scopes.session.data.set('currentUser', user)
  scopes.session.data.set('adminViewMode', true)
  grantAdmin(true)
  const release = bindAdminAccess(scopes)
  const context = { scopes, actions: new ActionLifecycle(connection) }
  const edit = createHilosContactsIntroLineEdit(
    context,
    createHilosContactsAdmin(context),
  )
  const incoming = (introLine: string, scope = page) =>
    ingest(scope, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: introLine },
    })
  incoming(initial)
  connection.connect()
  listeners.get('open')?.({})
  edit.start()
  cleanups.push(() => {
    edit.dispose()
    connection.close()
    release()
  })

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
  const receive = (text: string) => listeners.get('message')?.({ data: text })

  return {
    edit,
    page,
    scopes,
    grantAdmin,
    incoming,
    sent,
    run,
    results,
    failures,
    receive,
    success() {
      const requestId = JSON.parse(sent.at(-1) ?? '').requestId
      receive(
        JSON.stringify({
          type: 'action_success',
          requestId,
          data: { action: HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION },
        }),
      )
    },
  }
}

function openWith(h: ReturnType<typeof setup>, introLine: string) {
  expect(h.edit.open()).toBe(true)
  h.edit.patchForm({ introLine })
}

describe('createHilosContactsIntroLineEdit', () => {
  it('opens on an empty value, follows clean changes and preserves a draft during a load', async () => {
    const h = setup()
    expect(h.edit.open()).toBe(true)
    expect(h.edit.form.get().introLine).toBe('')
    expect(h.edit.canSave.get()).toBe(false)

    h.incoming('Published elsewhere.')
    expect(h.edit.form.get().introLine).toBe('Published elsewhere.')
    h.edit.patchForm({ introLine: '' })
    expect(h.edit.canSave.get()).toBe(true)

    h.page.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined)
    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.form.get().introLine).toBe('')
    expect(h.edit.state.get().gone).toBe(false)
    expect(h.edit.canSave.get()).toBe(false)
    await h.edit.save(h.run)
    expect(h.run).not.toHaveBeenCalled()

    h.incoming('Published elsewhere.')
    expect(h.edit.canSave.get()).toBe(true)
    h.incoming('')
    expect(h.edit.state.get().conflict).toBe(false)
    expect(h.edit.canSave.get()).toBe(false)
  })

  it('resolves competing edits explicitly and sends against the last accepted value', async () => {
    const h = setup('Initial line.')
    openWith(h, 'My line.')
    h.incoming('First incoming line.')
    expect(h.edit.state.get().conflict).toBe(true)
    expect(h.edit.form.get().introLine).toBe('My line.')
    expect(h.edit.noticeText.get()).toBe(
      'Changed elsewhere to "First incoming line.".',
    )
    await h.edit.save(h.run)
    expect(h.run).not.toHaveBeenCalled()

    h.edit.takeTheirs()
    expect(h.edit.form.get().introLine).toBe('First incoming line.')
    expect(h.edit.canSave.get()).toBe(false)

    h.edit.patchForm({ introLine: 'My next line.' })
    h.incoming('')
    h.edit.keepMine()
    expect(h.edit.form.get().introLine).toBe('My next line.')
    expect(h.run).not.toHaveBeenCalled()
    const pending = h.edit.save(h.run)
    expect(JSON.parse(h.sent.at(-1) ?? '').data).toEqual({
      introLine: 'My next line.',
      expectedIntroLine: '',
    })
    h.success()
    await pending
    expect(h.edit.opened.get()).toBe(false)
  })

  it('proves the update and clear wire requests and the correlated owner replies', async () => {
    const paddedLine = '  Reach our team here.  '
    async function proveRequest(
      contractCase: WireContractCase,
      original: string,
      draft: string,
    ) {
      const h = setup(original)
      openWith(h, draft)
      const pending = h.edit.save(h.run)
      contractCase.expectSent(h.sent.at(-1) ?? '')
      h.success()
      await pending
    }
    async function proveRefusal(contractCase: WireContractCase, draft: string) {
      const h = setup()
      openWith(h, draft)
      const pending = h.edit.save(h.run)
      h.receive(contractCase.text)
      await pending
      const { reason } = contractCase.frame.data as { reason: string }
      expect(h.failures[0]).toBeInstanceOf(ActionError)
      expect(h.failures[0]).toHaveProperty('message', reason)
      expect(h.edit.opened.get()).toBe(true)
      expect(h.edit.form.get().introLine).toBe(draft)
    }

    await readWireContract(
      'action/hilos_contacts_intro_line_update.json',
    ).prove({
      request: (contractCase) => proveRequest(contractCase, '', paddedLine),
      'request-clear-intro-line': (contractCase) =>
        proveRequest(contractCase, paddedLine, ''),
      reply: async (contractCase) => {
        const h = setup()
        openWith(h, paddedLine)
        const pending = h.edit.save(h.run)
        h.receive(contractCase.text)
        await pending
        const { message } = contractCase.frame.data as { message: string }
        expect(h.results).toEqual([{ message, reply: undefined }])
        expect(h.edit.opened.get()).toBe(false)
      },
      'refused-invalid-value': (contractCase) =>
        proveRefusal(contractCase, 'Our team.\nGet in touch.'),
      'refused-stale': (contractCase) => proveRefusal(contractCase, paddedLine),
    })
  })

  it('blocks saving after loss of write access and ignores a prior scope reply', async () => {
    const h = setup('Original line.')
    openWith(h, 'First draft.')
    h.grantAdmin(false)
    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.canSave.get()).toBe(false)
    await h.edit.save(h.run)
    expect(h.run).not.toHaveBeenCalled()

    h.grantAdmin(true)
    const pending = h.edit.save(h.run)
    expect(h.edit.saving.get()).toBe(true)
    const nextPage = h.scopes.openPage(HilosPages.CONTACTS)
    expect(h.edit.opened.get()).toBe(false)
    expect(h.edit.open()).toBe(false)
    h.incoming('Second scope line.', nextPage)
    openWith(h, 'Second draft.')

    h.success()
    await pending
    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.form.get().introLine).toBe('Second draft.')
    expect(h.edit.canSave.get()).toBe(true)
    h.edit.dispose()
    expect(h.edit.opened.get()).toBe(false)
  })
})
