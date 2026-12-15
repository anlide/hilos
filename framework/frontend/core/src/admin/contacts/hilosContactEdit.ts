import {
  createHilosRowEdit,
  type HilosRowEditSource,
  type HilosTrackedRowEdit,
} from '../../conflict/rowEditSession.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { hilosAdminAccess } from '../../session/adminAccess.js'
import { hilosTakeoverViewOnly } from '../../session/impersonation.js'
import { type Scope } from '../../state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
} from '../../state/signal.js'
import { HILOS_CONTACT_ADD_COPY } from './hilosContactAdd.js'
import {
  type HilosAdminContactItem,
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
} from './hilosContactsAdmin.js'

/** Tracked page action for saving one contact against its live snapshot. */
export const HILOS_CONTACTS_CONTACT_UPDATE_ACTION =
  'hilos_contacts_contact_update'

type ContactForm = {
  blockId: number
  type: string
  value: string
  label: string
}

type ContactFields = {
  address: string
  label: string | null
  blockId: number
}

type ContactAddress = Pick<ContactForm, 'type' | 'value'>

const FIELD_LABEL = {
  address: 'Type and value',
  label: HILOS_CONTACT_ADD_COPY.labelLabel,
  blockId: HILOS_CONTACT_ADD_COPY.blockLabel,
} as const

/** A tracked contact edit bound to the Contacts page scope it opened on. */
export interface HilosContactEdit extends Omit<
  HilosTrackedRowEdit<HilosAdminContactItem, ContactFields, ContactForm>,
  'open'
> {
  /** Open on a live contact, wherever it is in the current list. */
  open(contactId: number): boolean
}

function findLiveContact(state: HilosAdminContactsState, id: number) {
  for (const block of state.blocks) {
    const contact = block.contacts.find((item) => item.id === id)
    if (contact !== undefined) return contact
  }
  return undefined
}

function projectFields(
  contact: Omit<ContactForm, 'label'> & { label: string | null },
): ContactFields {
  // A contact address is one merge field even though the form and wire use two.
  return {
    address: JSON.stringify([contact.type, contact.value]),
    label: contact.label === '' ? null : contact.label,
    blockId: contact.blockId,
  }
}

function unpackAddress(address: string): ContactAddress {
  const [type, value] = JSON.parse(address) as [string, string]
  return { type, value }
}

/**
 * Edit a contact through the standard row session over the live Contacts list.
 *
 * @param context The project's page scopes and tracked action lifecycle.
 * @param state The current admin Contacts blocks and type catalog.
 */
export function createHilosContactEdit(
  context: HilosContactsAdminContext,
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosContactEdit {
  const heldId = createSignal<number | null>(null)
  const remembered = createSignal<HilosAdminContactItem | undefined>(undefined)
  const scope = computedSignal(() => context.scopes.page())
  let openedScope: Scope | undefined
  let teardown: Unsubscribe[] = []

  const source: HilosRowEditSource<HilosAdminContactItem> = {
    open(key) {
      const currentScope = scope.get()
      const current = state.get()
      if (currentScope?.key !== HilosPages.CONTACTS || current.loading)
        return null
      const contact = findLiveContact(current, Number(key))
      if (contact === undefined) return null
      openedScope = currentScope
      remembered.set(contact)
      heldId.set(contact.id)
      return contact
    },
    live: computedSignal(() => {
      const id = heldId.get()
      if (id === null || openedScope !== scope.get()) return undefined
      const current = state.get()
      return current.loading ? remembered.get() : findLiveContact(current, id)
    }),
    close() {
      heldId.set(null)
      remembered.set(undefined)
      openedScope = undefined
    },
  }

  function describeAddress(address: string): string {
    const { type, value } = unpackAddress(address)
    const typeLabel = state
      .get()
      .contactTypes.find((option) => option.key === type)
    return `${typeLabel?.label ?? type}: ${value}`
  }

  function describeBlock(id: number): string {
    return (
      state.get().blocks.find((block) => block.id === id)?.title ??
      HILOS_CONTACT_ADD_COPY.deletedBlockLabel
    )
  }

  const edit = createHilosRowEdit<
    HilosAdminContactItem,
    ContactFields,
    ContactForm
  >(source, {
    initial: { blockId: 0, type: '', value: '', label: '' },
    fields: projectFields,
    form: ({ blockId, type, value, label }) => ({
      blockId,
      type,
      value,
      label: label ?? '',
    }),
    draft: projectFields,
    take: (form, taken) => ({
      ...form,
      ...(taken.address === undefined ? {} : unpackAddress(taken.address)),
      label: taken.label === undefined ? form.label : (taken.label ?? ''),
      blockId: taken.blockId ?? form.blockId,
    }),
    valid(form) {
      const current = state.get()
      return (
        openedScope === scope.get() &&
        !current.loading &&
        hilosAdminAccess.get() === 'full' &&
        !hilosTakeoverViewOnly.get() &&
        form.value.trim() !== '' &&
        current.contactTypes.some((option) => option.key === form.type) &&
        current.blocks.some((block) => block.id === form.blockId)
      )
    },
    notice: {
      conflict: (verdict) =>
        (verdict.notice?.fields ?? [])
          .map((field) => {
            const values = verdict.fields
            const describe = (side: 'value' | 'incoming') => {
              switch (field) {
                case 'address':
                  return describeAddress(values.address[side])
                case 'blockId':
                  return describeBlock(values.blockId[side])
                case 'label':
                  return values.label[side] ?? 'No label'
              }
            }
            return `${FIELD_LABEL[field]} changed elsewhere to "${describe('incoming')}". Your draft: "${describe('value')}".`
          })
          .join(' '),
    },
  })

  return {
    ...edit,
    open(contactId) {
      if (edit.saving.get() || !Number.isInteger(contactId) || contactId <= 0)
        return false
      edit.close()
      return edit.open(String(contactId))
    },
    save(run) {
      if (!edit.canSave.get()) return Promise.resolve()
      return edit.save((draft) => {
        const live = source.live.get()
        if (live === undefined) return Promise.resolve(false)
        return run(
          context.actions.dispatch(HILOS_CONTACTS_CONTACT_UPDATE_ACTION, {
            id: live.id,
            blockId: draft.blockId,
            ...unpackAddress(draft.address),
            label: draft.label,
            expectedBlockId: live.blockId,
            expectedType: live.type,
            expectedValue: live.value,
            expectedLabel: live.label,
          }),
        )
      })
    },
    close() {
      if (!edit.saving.get()) edit.close()
    },
    start() {
      if (teardown.length > 0) return
      if (edit.opened.get() && openedScope !== scope.get()) edit.close()
      teardown = [
        subscribeSignal(scope, edit.close),
        subscribeSignal(state, (current) => {
          const id = heldId.get()
          if (id !== null && !current.loading) {
            remembered.set(findLiveContact(current, id))
          }
        }),
      ]
      edit.start()
    },
    dispose() {
      for (const off of teardown.splice(0)) off()
      edit.dispose()
    },
  }
}
