import { createHilosRowDelete } from '../../conflict/rowDelete.js'
import {
  type HilosActionRun,
  type HilosRowEditSource,
} from '../../conflict/rowEditSession.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../../state/signal.js'
import {
  type HilosAdminContactBlock,
  type HilosAdminContactItem,
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
} from './hilosContactsAdmin.js'

/** Tracked page action for deleting one contact by primary id. */
export const HILOS_CONTACTS_CONTACT_DELETE_ACTION =
  'hilos_contacts_contact_delete'

/** Words shared by the contact deletion confirmation window and its opener. */
export const HILOS_CONTACT_DELETE_COPY = {
  open: 'Delete contact',
  openFor: (label: string) => `Delete contact ${label}`,
  title: 'Delete contact',
  confirm: 'Delete',
  cancel: 'Cancel',
  refusalTitle: "Couldn't delete the contact",
  body: (blockTitle: string) =>
    `This permanently removes the contact from ${blockTitle}.`,
  deleted: 'This contact no longer exists.',
  changed: 'This contact changed. Close this window and confirm again.',
} as const

/** Snapshot of the contact captured when the confirmation opens. */
export interface HilosContactDeleteTarget {
  readonly id: number
  readonly blockId: number
  readonly blockTitle: string
  readonly type: string
  readonly typeLabel: string
  readonly label: string | null
  readonly value: string
  readonly displayText: string
}

/** A contact-deletion confirmation bound to one page scope and captured contact snapshot. */
export interface HilosContactDelete {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<HilosContactDeleteTarget | null>
  readonly saving: ReadonlySignal<boolean>
  /** Fit to submit regardless of a request in flight: the Delete button's look. */
  readonly submitAvailable: ReadonlySignal<boolean>
  /** Fit to submit with no request in flight: the submit handler's guard. */
  readonly canSubmit: ReadonlySignal<boolean>
  readonly notice: ReadonlySignal<{
    kind: 'deleted' | 'conflict'
    text: string
  } | null>
  start(): void
  open(contactId: number): void
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

/** A live contact with the block that owns it. */
interface HilosLiveContact {
  readonly block: HilosAdminContactBlock
  readonly contact: HilosAdminContactItem
}

/**
 * Find a live contact and its owning block by contact id.
 *
 * @param state Current admin contacts page state.
 * @param contactId Target contact primary id.
 */
function findLiveContact(
  state: HilosAdminContactsState,
  contactId: number,
): HilosLiveContact | undefined {
  for (const block of state.blocks) {
    for (const contact of block.contacts) {
      if (contact.id === contactId) {
        return { block, contact }
      }
    }
  }

  return undefined
}

/**
 * Check whether the live contact still carries the captured identity fields.
 *
 * Position, visibility, and owning block title changes do not invalidate the snapshot.
 *
 * @param captured Captured confirmation target.
 * @param live Current live contact row.
 */
function matchesCaptured(
  captured: HilosContactDeleteTarget,
  live: HilosAdminContactItem,
): boolean {
  return (
    live.id === captured.id &&
    live.blockId === captured.blockId &&
    live.type === captured.type &&
    live.label === captured.label &&
    live.value === captured.value
  )
}

/**
 * The contact the confirmation opened on, read from the admin Contacts state
 * by its id: nothing to take into focus, only the id to hold.
 *
 * @param state Reactive admin `/hilos/contacts` page state.
 */
function liveContactSource(
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosRowEditSource<HilosLiveContact> {
  const held = createSignal<number | null>(null)

  return {
    open(key) {
      const contactId = Number(key)
      if (!Number.isInteger(contactId) || contactId < 1) return null
      const found = findLiveContact(state.get(), contactId)
      if (found === undefined) return null
      held.set(contactId)

      return found
    },
    live: computedSignal(() => {
      const contactId = held.get()

      return contactId === null
        ? undefined
        : findLiveContact(state.get(), contactId)
    }),
    close() {
      held.set(null)
    },
  }
}

/**
 * Observe a live contact from the admin Contacts state while a delete confirmation is open.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param state Reactive admin `/hilos/contacts` page state.
 */
export function createHilosContactDelete(
  context: HilosContactsAdminContext,
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosContactDelete {
  const remove = createHilosRowDelete<
    HilosLiveContact,
    HilosContactDeleteTarget
  >({
    source: liveContactSource(state),
    capture: ({ block, contact }) => ({
      id: contact.id,
      blockId: contact.blockId,
      blockTitle: block.title,
      type: contact.type,
      typeLabel: contact.typeLabel,
      label: contact.label,
      value: contact.value,
      displayText: contact.displayText,
    }),
    unchanged: (captured, live) => matchesCaptured(captured, live.contact),
    // Away from `/hilos/contacts` the state reads as loading too.
    ready: computedSignal(() => !state.get().loading),
    page: { get: () => context.scopes.page() },
    words: {
      deleted: HILOS_CONTACT_DELETE_COPY.deleted,
      changed: HILOS_CONTACT_DELETE_COPY.changed,
    },
  })

  return {
    openState: remove.openState,
    target: remove.target,
    saving: remove.saving,
    submitAvailable: remove.submitAvailable,
    canSubmit: remove.canSubmit,
    notice: remove.notice,
    start: () => remove.start(),
    open(contactId) {
      remove.open(String(contactId))
    },
    submit: (run) =>
      remove.submit(
        (captured) =>
          context.actions.dispatch(HILOS_CONTACTS_CONTACT_DELETE_ACTION, {
            id: captured.id,
          }),
        run,
      ),
    close: () => remove.close(),
    dispose: () => remove.dispose(),
  }
}
