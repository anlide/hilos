import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  createHilosContactsAdmin,
  createHilosContactsBlockEdit,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACTS_BLOCK_ADD_COPY,
  HILOS_CONTACTS_BLOCK_EDIT_COPY,
  HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
  type HilosContactsAdminContext,
} from '../../../src/admin/contacts/index.js'
import {
  HILOS_ROW_EDIT_COPY,
  type HilosActionRun,
} from '../../../src/conflict/rowEditSession.js'
import {
  ActionError,
  ActionLifecycle,
} from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import {
  bindAdminAccess,
  hilosAdminAccess,
} from '../../../src/session/adminAccess.js'
import {
  bindImpersonation,
  hilosTakeoverViewOnly,
} from '../../../src/session/impersonation.js'
import { DEFAULT_IMPERSONATION_POLICY } from '../../../src/session/sessionScope.js'
import { USER_ENTITY_TYPE } from '../../../src/state/entity.js'
import { ingest } from '../../../src/state/normalizer.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { readWireContract } from '../../wireContract/wireContract.js'

const cleanups: Array<() => void> = []
let accessRelease: (() => void) | undefined

afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  accessRelease?.()
  accessRelease = undefined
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

function grantAdmin(scopes: ScopeManager): void {
  accessRelease?.()
  accessRelease = undefined
  scopes.session.data.set('currentUser', { type: USER_ENTITY_TYPE, id: 1 })
  scopes.session.entities.upsert(
    { type: USER_ENTITY_TYPE, id: 1 },
    { id: 1, name: 'Ada', admin: true },
  )
  scopes.session.data.set('adminViewMode', false)
  accessRelease = bindAdminAccess(scopes)
}

/** Real connection, scopes and admin Contacts state, with an administrator bound. */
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
  const edit = createHilosContactsBlockEdit(context, state)
  grantAdmin(scopes)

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
  edit.start()
  cleanups.push(() => {
    edit.dispose()
    connection.close()
  })

  return {
    edit,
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
            action: HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
            requestId,
            ...(success
              ? { message: 'Contact block saved.' }
              : { reason: 'Block title cannot be empty.' }),
          },
        }),
      })
    },
  }
}

function lastAction(
  sent: Array<Record<string, unknown>>,
): Record<string, unknown> {
  const frame = [...sent].reverse().find((item) => item.type === 'action')
  expect(frame).toBeDefined()
  return frame!.data as Record<string, unknown>
}

describe('createHilosContactsBlockEdit', () => {
  it('shares the add-block field words and the edit window words', () => {
    expect(HILOS_CONTACTS_BLOCK_UPDATE_ACTION).toBe(
      'hilos_contacts_block_update',
    )
    expect(HILOS_CONTACTS_BLOCK_EDIT_COPY.titleLabel).toBe(
      HILOS_CONTACTS_BLOCK_ADD_COPY.titleLabel,
    )
    expect(HILOS_CONTACTS_BLOCK_EDIT_COPY.descriptionLabel).toBe(
      HILOS_CONTACTS_BLOCK_ADD_COPY.descriptionLabel,
    )
    expect(HILOS_CONTACTS_BLOCK_EDIT_COPY.descriptionHint).toBe(
      HILOS_CONTACTS_BLOCK_ADD_COPY.descriptionHint,
    )
    expect(HILOS_CONTACTS_BLOCK_EDIT_COPY).toMatchObject({
      open: 'Edit',
      title: 'Edit block',
      save: 'Save',
      cancel: 'Cancel',
      refusalTitle: "Couldn't save the block",
    })
    expect(HILOS_CONTACTS_BLOCK_EDIT_COPY.openForBlock('General')).toBe(
      'Edit block General',
    )
    expect(HILOS_CONTACTS_BLOCK_EDIT_COPY.changed('Title', 'Other')).toBe(
      'Title changed elsewhere to "Other".',
    )
  })

  it('opens on the live row, showing a missing description as an empty field', () => {
    const h = setup()
    expect(h.edit.open(2)).toBe(true)
    expect(h.edit.form.get()).toEqual({ title: 'Empty block', description: '' })
    expect(h.edit.canSave.get()).toBe(false)

    h.edit.patchForm({ title: 'Named' })
    expect(h.edit.canSave.get()).toBe(true)
    expect(h.edit.saveAvailable.get()).toBe(true)
  })

  it('does not open while loading, on another page, or for a missing id', () => {
    const unloaded = setup(false)
    expect(unloaded.edit.open(1)).toBe(false)

    const h = setup()
    for (const badId of [0, -1, 1.5, 999]) {
      expect(h.edit.open(badId)).toBe(false)
    }
    h.scopes.openPage(HilosPages.DASHBOARD)
    expect(h.edit.open(1)).toBe(false)
  })

  it('takes an untouched field from the other side and sends that live pair', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'Mine' })

    ingest(h.page, {
      entities: {
        [CONTACT_BLOCKS_SLOT]: { id: 1, description: 'Foreign line' },
      },
    })

    expect(h.edit.form.get()).toEqual({
      title: 'Mine',
      description: 'Foreign line',
    })
    expect(h.edit.state.get().conflict).toBe(false)
    expect(h.edit.noticeText.get()).toBe(HILOS_ROW_EDIT_COPY.updated)

    const pending = h.edit.save(h.run)
    expect(lastAction(h.sent)).toEqual({
      id: 1,
      title: 'Mine',
      description: 'Foreign line',
      expectedTitle: 'General',
      expectedDescription: 'Foreign line',
    })
    h.reply()
    await pending
    expect(h.edit.opened.get()).toBe(false)
  })

  it('treats both sides reaching the same text as no conflict and does not send', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'Shared' })
    ingest(h.page, {
      entities: { [CONTACT_BLOCKS_SLOT]: { id: 1, title: 'Shared' } },
    })

    expect(h.edit.form.get().title).toBe('Shared')
    expect(h.edit.state.get().conflict).toBe(false)
    expect(h.edit.canSave.get()).toBe(false)
    await h.edit.save(h.run)
    expect(h.sent.filter((frame) => frame.type === 'action')).toEqual([])
    expect(h.edit.opened.get()).toBe(false)
  })

  it('names both conflicting fields, and Keep mine sends the live pair', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'Mine title', description: 'Mine line' })
    ingest(h.page, {
      entities: {
        [CONTACT_BLOCKS_SLOT]: {
          id: 1,
          title: 'Other',
          description: 'Elsewhere',
        },
      },
    })

    expect(h.edit.state.get().conflict).toBe(true)
    expect(h.edit.canSave.get()).toBe(false)
    expect(h.edit.noticeText.get()).toBe(
      'Title changed elsewhere to "Other". Description changed elsewhere to "Elsewhere".',
    )
    expect(h.edit.form.get()).toEqual({
      title: 'Mine title',
      description: 'Mine line',
    })

    h.edit.keepMine()
    expect(h.edit.form.get()).toEqual({
      title: 'Mine title',
      description: 'Mine line',
    })
    expect(h.edit.canSave.get()).toBe(true)

    const pending = h.edit.save(h.run)
    expect(lastAction(h.sent)).toEqual({
      id: 1,
      title: 'Mine title',
      description: 'Mine line',
      expectedTitle: 'Other',
      expectedDescription: 'Elsewhere',
    })
    h.reply()
    await pending
  })

  it('sends the live pair after Take theirs', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'Mine title', description: 'Mine line' })
    ingest(h.page, {
      entities: {
        [CONTACT_BLOCKS_SLOT]: {
          id: 1,
          title: 'Other',
          description: 'Elsewhere',
        },
      },
    })
    h.edit.takeTheirs()
    expect(h.edit.form.get()).toEqual({
      title: 'Other',
      description: 'Elsewhere',
    })
    h.edit.patchForm({ title: 'After' })

    const pending = h.edit.save(h.run)
    expect(lastAction(h.sent)).toEqual({
      id: 1,
      title: 'After',
      description: 'Elsewhere',
      expectedTitle: 'Other',
      expectedDescription: 'Elsewhere',
    })
    h.reply()
    await pending
  })

  it('sends a cleared description as null and the stored description as expected', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ description: '' })
    const pending = h.edit.save(h.run)
    expect(lastAction(h.sent)).toEqual({
      id: 1,
      title: 'General',
      description: null,
      expectedTitle: 'General',
      expectedDescription: 'Main desk',
    })
    h.reply()
    await pending
  })

  it('keeps the draft and blocks Save when the block is deleted', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'Draft title', description: 'Draft line' })
    ingest(h.page, {
      lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] } },
    })

    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.form.get()).toEqual({
      title: 'Draft title',
      description: 'Draft line',
    })
    expect(h.edit.state.get().gone).toBe(true)
    expect(h.edit.saveLabel.get()).toBe(HILOS_ROW_EDIT_COPY.gone)
    expect(h.edit.canSave.get()).toBe(false)
    await h.edit.save(h.run)
    expect(h.run).not.toHaveBeenCalled()
  })

  it('does not treat a load as deletion', () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'Draft title' })
    h.page.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined)

    expect(h.state.get().loading).toBe(true)
    expect(h.state.get().blocks).toEqual([])
    expect(h.edit.form.get().title).toBe('Draft title')
    expect(h.edit.state.get().gone).toBe(false)
    expect(h.edit.canSave.get()).toBe(true)
  })

  it('keeps the draft when the server refuses', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'Draft title' })
    const pending = h.edit.save(h.run)
    h.reply(String(h.sent.at(-1)?.requestId), false)
    await pending

    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.form.get().title).toBe('Draft title')
    expect(h.edit.saving.get()).toBe(false)
    expect(h.failures[0]).toBeInstanceOf(ActionError)
  })

  it('ignores a late reply after the scope changes and after a new opening', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'First' })
    const old = h.edit.save(h.run)
    const oldId = String(h.sent.at(-1)?.requestId)

    h.scopes.openPage(HilosPages.CONTACTS)
    expect(h.edit.opened.get()).toBe(false)
    h.reply(oldId)
    await old
    expect(h.edit.opened.get()).toBe(false)

    h.edit.dispose()
    h.edit.start()
    ingest(h.scopes.page()!, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Reach out directly.' },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            {
              itemKey: 1,
              slots: { [CONTACT_BLOCKS_SLOT]: blockFields() },
            },
          ],
        },
      },
    })
    expect(h.edit.open(1)).toBe(true)
    h.edit.patchForm({ title: 'Second' })
    const fresh = h.edit.save(h.run)
    h.reply(oldId)
    expect(h.edit.opened.get()).toBe(true)
    expect(h.edit.form.get().title).toBe('Second')
    h.reply()
    await fresh
    expect(h.edit.opened.get()).toBe(false)
  })

  it('uses one save verdict for a second submit while the first is in flight', async () => {
    const h = setup()
    h.edit.open(1)
    h.edit.patchForm({ title: 'Draft title' })
    expect(h.edit.canSave.get()).toBe(h.edit.saveAvailable.get())

    const pending = h.edit.save(h.run)
    expect(h.edit.saving.get()).toBe(true)
    expect(h.edit.saveAvailable.get()).toBe(true)
    expect(h.edit.canSave.get()).toBe(false)
    await h.edit.save(h.run)
    expect(h.sent.filter((frame) => frame.type === 'action')).toHaveLength(1)

    h.reply()
    await pending
    expect(h.edit.opened.get()).toBe(false)
  })

  it('does not send for a viewer or a view-only takeover', async () => {
    const viewer = setup()
    viewer.scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 1 },
      { id: 1, name: 'Ada', admin: false },
    )
    viewer.scopes.session.data.set('adminViewMode', true)
    expect(hilosAdminAccess.get()).toBe('view')
    viewer.edit.open(1)
    viewer.edit.patchForm({ title: 'Draft title' })
    expect(viewer.edit.canSave.get()).toBe(false)
    await viewer.edit.save(viewer.run)
    expect(viewer.sent.filter((frame) => frame.type === 'action')).toEqual([])

    const takeover = setup()
    takeover.scopes.session.data.set('impersonatedBy', {
      type: USER_ENTITY_TYPE,
      id: 2,
    })
    takeover.scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 2 },
      { id: 2, name: 'Ada', admin: true },
    )
    takeover.scopes.session.data.set('impersonationPolicy', {
      ...DEFAULT_IMPERSONATION_POLICY,
      viewOnly: true,
    })
    cleanups.push(bindImpersonation(takeover.scopes, takeover.actions))
    expect(hilosAdminAccess.get()).toBe('full')
    expect(hilosTakeoverViewOnly.get()).toBe(true)
    takeover.edit.open(1)
    takeover.edit.patchForm({ title: 'Draft title' })
    expect(takeover.edit.canSave.get()).toBe(false)
    await takeover.edit.save(takeover.run)
    expect(takeover.sent.filter((frame) => frame.type === 'action')).toEqual([])
  })

  it('proves the update wire sample', async () => {
    await readWireContract('action/hilos_contacts_block_update.json').prove({
      request: async (contractCase) => {
        const h = setup()
        h.edit.open(1)
        h.edit.patchForm({
          title: 'Support',
          description: 'Direct lines for the team.',
        })
        const pending = h.edit.save(h.run)
        contractCase.expectSent(h.rawSent.at(-1) ?? '')
        h.edit.dispose()
        h.reply('1')
        await pending
      },
      'request-clear-description': async (contractCase) => {
        const h = setup()
        ingest(h.page, {
          entities: {
            [CONTACT_BLOCKS_SLOT]: { id: 1, description: null },
          },
        })
        h.edit.open(1)
        h.edit.patchForm({ title: 'Support' })
        const pending = h.edit.save(h.run)
        contractCase.expectSent(h.rawSent.at(-1) ?? '')
        h.edit.dispose()
        h.reply('1')
        await pending
      },
      reply: async (contractCase) => {
        const h = setup()
        h.edit.open(1)
        h.edit.patchForm({ title: 'Support' })
        const pending = h.edit.save(h.run)
        h.receive(contractCase.text)
        await pending
        expect(h.edit.opened.get()).toBe(false)
        expect(h.results).toEqual([
          { message: 'Contact block saved.', reply: undefined },
        ])
      },
      'refused-empty-title': async (contractCase) => {
        const h = setup()
        await refuseAndKeepDraft(h, contractCase.text, 'Draft title')
      },
      'refused-stale': async (contractCase) => {
        const h = setup()
        await refuseAndKeepDraft(h, contractCase.text, 'Draft title')
      },
      'refused-missing': async (contractCase) => {
        const h = setup()
        await refuseAndKeepDraft(h, contractCase.text, 'Draft title')
      },
    })
  })
})

async function refuseAndKeepDraft(
  h: ReturnType<typeof setup>,
  text: string,
  title: string,
): Promise<void> {
  h.edit.open(1)
  h.edit.patchForm({ title })
  const pending = h.edit.save(h.run)
  h.receive(text)
  await pending
  expect(h.edit.opened.get()).toBe(true)
  expect(h.edit.form.get().title).toBe(title)
  expect(h.failures[0]).toBeInstanceOf(ActionError)
}
