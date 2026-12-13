import { type HilosActionRun } from '../../conflict/rowEditSession.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type Scope } from '../../state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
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

/**
 * Find a live contact and its owning block by contact id.
 *
 * @param state Current admin contacts page state.
 * @param contactId Target contact primary id.
 */
function findLiveContact(
  state: HilosAdminContactsState,
  contactId: number,
):
  | {
      readonly block: HilosAdminContactBlock
      readonly contact: HilosAdminContactItem
    }
  | undefined {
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
 * Observe a live contact from the admin Contacts state while a delete confirmation is open.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param state Reactive admin `/hilos/contacts` page state.
 */
export function createHilosContactDelete(
  context: HilosContactsAdminContext,
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosContactDelete {
  const openState = createSignal(false)
  const target = createSignal<HilosContactDeleteTarget | null>(null)
  const saving = createSignal(false)
  const notice =
    createSignal<ReturnType<HilosContactDelete['notice']['get']>>(null)
  let openedScope: Scope | undefined
  let generation = 0
  let teardown: Unsubscribe[] = []

  const submitAvailable = computedSignal(() => {
    const captured = target.get()
    if (
      !openState.get() ||
      captured === null ||
      openedScope !== context.scopes.page() ||
      openedScope?.key !== HilosPages.CONTACTS ||
      notice.get() !== null
    ) {
      return false
    }
    if (saving.get()) return true
    const current = state.get()
    if (current.loading) return false
    const found = findLiveContact(current, captured.id)

    return found !== undefined && matchesCaptured(captured, found.contact)
  })
  const canSubmit = computedSignal(() => submitAvailable.get() && !saving.get())

  function reset(): void {
    generation++
    openedScope = undefined
    openState.set(false)
    target.set(null)
    saving.set(false)
    notice.set(null)
  }

  function observe(): void {
    const captured = target.get()
    if (!openState.get() || captured === null || saving.get()) return
    const current = state.get()
    if (current.loading) return
    const found = findLiveContact(current, captured.id)
    if (found === undefined) {
      notice.set({
        kind: 'deleted',
        text: HILOS_CONTACT_DELETE_COPY.deleted,
      })
    } else if (
      !matchesCaptured(captured, found.contact) &&
      notice.get()?.kind !== 'deleted'
    ) {
      notice.set({
        kind: 'conflict',
        text: HILOS_CONTACT_DELETE_COPY.changed,
      })
    }
  }

  return {
    openState,
    target,
    saving,
    submitAvailable,
    canSubmit,
    notice,
    start() {
      if (teardown.length > 0) return
      if (openState.get() && openedScope !== context.scopes.page()) reset()
      observe()
      teardown = [
        subscribeSignal({ get: () => context.scopes.page() }, reset),
        subscribeSignal(state, observe),
      ]
    },
    open(contactId) {
      if (saving.get()) return
      reset()
      const scope = context.scopes.page()
      const current = state.get()
      if (
        scope?.key !== HilosPages.CONTACTS ||
        current.loading ||
        !Number.isInteger(contactId) ||
        contactId < 1
      )
        return
      const found = findLiveContact(current, contactId)
      if (found === undefined) return
      openedScope = scope
      target.set({
        id: found.contact.id,
        blockId: found.contact.blockId,
        blockTitle: found.block.title,
        type: found.contact.type,
        typeLabel: found.contact.typeLabel,
        label: found.contact.label,
        value: found.contact.value,
        displayText: found.contact.displayText,
      })
      openState.set(true)
    },
    async submit(run) {
      if (!canSubmit.get()) return
      const captured = target.get()!
      const attempt = generation
      saving.set(true)
      try {
        const success = await run(
          context.actions.dispatch(HILOS_CONTACTS_CONTACT_DELETE_ACTION, {
            id: captured.id,
          }),
        )
        if (generation === attempt && success) reset()
      } finally {
        // A late reply must not close or mutate a replacement window.
        if (generation === attempt) {
          saving.set(false)
          observe()
        }
      }
    },
    close() {
      if (!saving.get()) reset()
    },
    dispose() {
      for (const off of teardown.splice(0)) off()
      reset()
    },
  }
}
