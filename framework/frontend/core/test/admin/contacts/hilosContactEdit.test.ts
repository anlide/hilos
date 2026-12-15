import { afterEach, describe, expect, it } from 'vitest'

import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  createHilosContactEdit,
  createHilosContactsAdmin,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACT_TYPES_KEY,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
} from '../../../src/admin/contacts/index.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { bindAdminAccess } from '../../../src/session/adminAccess.js'
import { USER_ENTITY_TYPE } from '../../../src/state/entity.js'
import { ingest } from '../../../src/state/normalizer.js'
import { ScopeManager, type Scope } from '../../../src/state/ScopeManager.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

const cleanups: (() => void)[] = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
})

const STALE =
  'The contact changed elsewhere. Review the current values and save again.'

function setup() {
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
  const actions = new ActionLifecycle(connection)
  const context = { scopes, actions }
  const user = { type: USER_ENTITY_TYPE, id: 1 }
  scopes.session.entities.upsert(user, { admin: true })
  scopes.session.data.set('currentUser', user)
  cleanups.push(bindAdminAccess(scopes))

  function openScope(overrides: Record<string, unknown> = {}): Scope {
    const page = scopes.openPage(HilosPages.CONTACTS)
    ingest(page, {
      data: {
        [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: '',
        [HILOS_ADMIN_CONTACT_TYPES_KEY]: [
          {
            key: 'email',
            label: 'Email',
            icon: 'bi-envelope',
            hint: 'Email address',
          },
          {
            key: 'linkedin',
            label: 'LinkedIn',
            icon: 'bi-linkedin',
            hint: 'Profile path',
          },
          {
            key: 'github',
            label: 'GitHub',
            icon: 'bi-github',
            hint: 'Repository path',
          },
        ],
      },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: ['General', 'Project', 'Archive'].map((title, index) => {
            const id = index + 1
            return {
              itemKey: id,
              slots: { [CONTACT_BLOCKS_SLOT]: { id, title, position: id } },
            }
          }),
        },
        [HILOS_ADMIN_CONTACTS_LIST]: {
          items: [
            {
              itemKey: 1,
              slots: {
                [CONTACTS_SLOT]: {
                  id: 1,
                  blockId: 1,
                  type: 'email',
                  typeLabel: 'Email',
                  value: 'support@example.com',
                  label: 'Support',
                  icon: 'bi-envelope',
                  href: 'mailto:support@example.com',
                  position: 1,
                  visible: true,
                  ...overrides,
                },
              },
            },
          ],
        },
      },
    })
    return page
  }

  openScope()
  const edit = createHilosContactEdit(
    context,
    createHilosContactsAdmin(context),
  )
  connection.connect()
  listeners.get('open')?.({})
  edit.start()
  cleanups.push(() => {
    edit.dispose()
    connection.close()
  })

  const results: unknown[] = []
  const failures: string[] = []
  const run: HilosActionRun = async (handle) => {
    try {
      results.push(await handle.done)
      return true
    } catch (error) {
      failures.push((error as Error).message)
      return false
    }
  }

  const last = () =>
    JSON.parse(sent.at(-1)!) as {
      requestId: string
      action: string
      data: Record<string, unknown>
    }
  const receive = (text: string) => listeners.get('message')?.({ data: text })

  return {
    edit,
    openScope,
    run,
    sent,
    last,
    results,
    failures,
    receive,
    update(fields: Record<string, unknown>) {
      ingest(scopes.page()!, {
        entities: { [CONTACTS_SLOT]: { id: 1, ...fields } },
      })
    },
    remove(list: string, id: number) {
      ingest(scopes.page()!, { lists: { [list]: { deleted: [id] } } })
    },
    reply(requestId = last().requestId, reason?: string) {
      receive(
        JSON.stringify({
          type: reason === undefined ? 'action_success' : 'action_error',
          requestId,
          outcome: reason === undefined ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
            requestId,
            ...(reason === undefined
              ? { message: 'Contact saved.' }
              : { reason }),
          },
        }),
      )
    },
  }
}

describe('createHilosContactEdit', () => {
  it('opens the current contact and follows the same id through a move', () => {
    const h = setup()
    expect(h.edit.open(99)).toBe(false)
    h.update({ label: 'Live support', visible: false })
    expect(h.edit.open(1)).toBe(true)
    expect(h.edit.form.get()).toEqual({
      blockId: 1,
      type: 'email',
      value: 'support@example.com',
      label: 'Live support',
    })
    h.update({ blockId: 2, position: 3, visible: true })
    expect(h.edit.form.get().blockId).toBe(2)
    expect(h.edit.state.get()).toMatchObject({
      gone: false,
      conflict: false,
      dirty: false,
    })
    expect(h.edit.canSave.get()).toBe(false)
  })

  it('keeps a local label across an incoming move and settles when labels match', () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ label: 'My support desk' })
    h.update({ blockId: 2 })
    expect(h.edit.form.get()).toMatchObject({
      blockId: 2,
      label: 'My support desk',
    })
    expect(h.edit.state.get().conflict).toBe(false)
    expect(h.edit.canSave.get()).toBe(true)

    h.update({ label: 'My support desk' })
    expect(h.edit.state.get()).toMatchObject({ conflict: false, dirty: false })
    expect(h.edit.canSave.get()).toBe(false)
    h.update({ label: null })
    expect(h.edit.form.get().label).toBe('')
    expect(h.edit.state.get().conflict).toBe(false)
  })

  it.each(['keepMine', 'takeTheirs'] as const)(
    'treats type and value as one address when choosing %s',
    (choice) => {
      const h = setup()
      h.update({ type: 'linkedin', value: 'in/alice' })
      h.edit.open(1)
      h.edit.patchForm({ type: 'github' })
      h.update({ value: 'in/bob' })
      expect(h.edit.state.get().conflict).toBe(true)
      expect(h.edit.noticeText.get()).toContain('LinkedIn: in/bob')
      expect(h.edit.noticeText.get()).toContain('GitHub: in/alice')
      expect(h.edit.form.get()).toMatchObject({
        type: 'github',
        value: 'in/alice',
      })
      expect(h.edit.canSave.get()).toBe(false)
      h.edit[choice]()
      const kept = choice === 'keepMine'
      expect(h.edit.form.get()).toMatchObject(
        kept
          ? { type: 'github', value: 'in/alice' }
          : { type: 'linkedin', value: 'in/bob' },
      )
      expect(h.edit.state.get().conflict).toBe(false)
      expect(h.edit.canSave.get()).toBe(kept)
    },
  )

  it('names both conflicting blocks and saves against the live fields after a choice', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ blockId: 2 })
    h.update({ blockId: 3, label: null, value: 'live@example.com' })
    expect(h.edit.noticeText.get()).toContain(
      'Block changed elsewhere to "Archive"',
    )
    expect(h.edit.noticeText.get()).toContain('Your draft: "Project"')
    expect(h.edit.canSave.get()).toBe(false)
    h.edit.keepMine()

    const pending = h.edit.save(h.run)
    expect(h.last().data).toEqual({
      id: 1,
      blockId: 2,
      type: 'email',
      value: 'live@example.com',
      label: null,
      expectedBlockId: 3,
      expectedType: 'email',
      expectedValue: 'live@example.com',
      expectedLabel: null,
    })
    h.reply()
    await pending
  })

  it('keeps the draft when the target block disappears and again when the contact disappears', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ blockId: 2, label: 'Draft' })
    h.remove(HILOS_ADMIN_CONTACT_BLOCKS_LIST, 2)
    expect(h.edit.state.get().gone).toBe(false)
    expect(h.edit.form.get()).toMatchObject({ blockId: 2, label: 'Draft' })
    expect(h.edit.canSave.get()).toBe(false)
    await h.edit.save(h.run)
    h.edit.patchForm({ blockId: 3 })
    expect(h.edit.canSave.get()).toBe(true)

    h.remove(HILOS_ADMIN_CONTACTS_LIST, 1)
    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.state.get()).toMatchObject({
      gone: true,
      conflict: false,
      dirty: true,
    })
    expect(h.edit.form.get()).toMatchObject({ blockId: 3, label: 'Draft' })
    expect(h.edit.saveLabel.get()).toBe('Deleted')
    await h.edit.save(h.run)
    expect(h.sent).toEqual([])
  })

  it('keeps a refused draft and isolates a late reply from the next scope and save', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ label: 'First draft' })
    const refused = h.edit.save(h.run)
    h.reply(undefined, STALE)
    await refused
    expect(h.failures).toEqual([STALE])
    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.form.get().label).toBe('First draft')
    h.update({ blockId: 2 })
    expect(h.edit.form.get()).toMatchObject({
      blockId: 2,
      label: 'First draft',
    })
    expect(h.sent).toHaveLength(1)

    const old = h.edit.save(h.run)
    expect(h.last().data).toMatchObject({ blockId: 2, expectedBlockId: 2 })
    const oldId = h.last().requestId
    h.openScope({ label: 'Other page' })
    expect(h.edit.opened.get()).toBe(false)
    h.edit.open(1)
    h.edit.patchForm({ label: 'Second draft' })
    const current = h.edit.save(h.run)
    h.reply(oldId)
    await old
    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.saving.get()).toBe(true)
    expect(h.edit.form.get().label).toBe('Second draft')
    h.reply()
    await current
    expect(h.edit.opened.get()).toBe(false)
  })

  it('sends and settles every tracked update wire sample', async () => {
    async function request(text: (frame: string) => void, label: string) {
      const h = setup()
      h.edit.open(1)
      h.edit.patchForm({ blockId: 2, value: 'help@example.com', label })
      const pending = h.edit.save(h.run)
      text(h.sent.at(-1)!)
      h.reply()
      await pending
    }

    async function refusal(sample: WireContractCase) {
      const h = setup()
      h.edit.open(1)
      h.edit.patchForm({ value: 'draft@example.com' })
      const pending = h.edit.save(h.run)
      h.receive(sample.text)
      await pending
      const { reason } = sample.frame.data as WireJsonObject
      expect(h.failures).toEqual([reason])
      expect(h.edit.opened.get()).toBe(true)
      expect(h.edit.form.get().value).toBe('draft@example.com')
    }

    await readWireContract('action/hilos_contacts_contact_update.json').prove({
      request: (sample) =>
        request((frame) => sample.expectSent(frame), 'Help desk'),
      'request-clear-label': (sample) =>
        request((frame) => sample.expectSent(frame), ''),
      reply: async (sample) => {
        const h = setup()
        h.edit.open(1)
        h.edit.patchForm({ label: 'Help desk' })
        const pending = h.edit.save(h.run)
        expect(h.edit.saving.get()).toBe(true)
        expect(h.edit.opened.get()).toBe(true)
        await h.edit.save(h.run)
        expect(h.sent).toHaveLength(1)
        h.receive(sample.text)
        await pending
        expect(h.edit.opened.get()).toBe(false)
        const { message } = sample.frame.data as WireJsonObject
        expect(typeof message).toBe('string')
        expect(h.results).toEqual([{ message, reply: undefined }])
      },
      'refused-invalid-value': refusal,
      'refused-stale': refusal,
      'refused-missing': refusal,
    })
  })
})
