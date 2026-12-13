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
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
} from './hilosContactsAdmin.js'

/** Tracked page action for deleting the captured contact block and all of its contacts. */
export const HILOS_CONTACTS_BLOCK_DELETE_ACTION = 'hilos_contacts_block_delete'

/** Words shared by the contact block deletion modal and its opener. */
export const HILOS_CONTACTS_BLOCK_DELETE_COPY = {
  open: 'Delete block',
  openForBlock: (title: string) => `Delete block ${title}`,
  title: 'Delete block',
  confirm: 'Delete',
  cancel: 'Cancel',
  refusalTitle: "Couldn't delete the block",
  body: (title: string, contactCount: number) => {
    if (contactCount === 0) {
      return `Block "${title}" has no contacts and will be deleted.`
    }
    if (contactCount === 1) {
      return `Block "${title}" and its 1 contact will be deleted.`
    }
    return `Block "${title}" and its ${contactCount} contacts will be deleted.`
  },
  deleted: 'The contact block no longer exists.',
  changed:
    'The contact block or its contacts changed. Close this window and confirm again.',
} as const

/** The block identity, title and contact count captured when the confirmation opens. */
export type HilosContactsBlockDeleteTarget = {
  readonly id: number
  readonly expectedTitle: string
  readonly expectedContactCount: number
}

/** A confirmation bound to one `/hilos/contacts` page scope and captured contact block. */
export interface HilosContactsBlockDelete {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<HilosContactsBlockDeleteTarget | null>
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
  open(blockId: number): void
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

/**
 * Find a live contact block by primary id.
 *
 * @param blocks Current ordered blocks in the admin Contacts state.
 * @param id Target block primary id.
 */
function findLiveBlock(
  blocks: readonly HilosAdminContactBlock[],
  id: number,
): HilosAdminContactBlock | undefined {
  return blocks.find((block) => block.id === id)
}

/**
 * Drive contact block deletion confirmation over the live admin Contacts state.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param state Reactive admin `/hilos/contacts` state holding live blocks and contacts.
 */
export function createHilosContactsBlockDelete(
  context: HilosContactsAdminContext,
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosContactsBlockDelete {
  const openState = createSignal(false)
  const target = createSignal<HilosContactsBlockDeleteTarget | null>(null)
  const saving = createSignal(false)
  const notice =
    createSignal<ReturnType<HilosContactsBlockDelete['notice']['get']>>(null)
  let openedScope: Scope | undefined
  let generation = 0
  let teardown: Unsubscribe[] = []

  const submitAvailable = computedSignal(() => {
    const captured = target.get()
    const current = state.get()
    if (
      !openState.get() ||
      captured === null ||
      openedScope !== context.scopes.page() ||
      openedScope?.key !== HilosPages.CONTACTS ||
      current.loading ||
      notice.get() !== null
    ) {
      return false
    }
    const live = findLiveBlock(current.blocks, captured.id)
    return (
      live !== undefined &&
      live.title === captured.expectedTitle &&
      live.contacts.length === captured.expectedContactCount
    )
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
    if (!openState.get() || captured === null) return
    const current = state.get()
    if (current.loading) return
    const live = findLiveBlock(current.blocks, captured.id)
    if (live === undefined) {
      notice.set({
        kind: 'deleted',
        text: HILOS_CONTACTS_BLOCK_DELETE_COPY.deleted,
      })
    } else if (
      (live.title !== captured.expectedTitle ||
        live.contacts.length !== captured.expectedContactCount) &&
      notice.get()?.kind !== 'deleted'
    ) {
      notice.set({
        kind: 'conflict',
        text: HILOS_CONTACTS_BLOCK_DELETE_COPY.changed,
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
    open(blockId) {
      if (saving.get()) return
      reset()
      const scope = context.scopes.page()
      const current = state.get()
      if (
        scope?.key !== HilosPages.CONTACTS ||
        current.loading ||
        !Number.isInteger(blockId) ||
        blockId <= 0
      ) {
        return
      }
      const live = findLiveBlock(current.blocks, blockId)
      if (live === undefined || live.title.trim() === '') return
      openedScope = scope
      target.set({
        id: live.id,
        expectedTitle: live.title,
        expectedContactCount: live.contacts.length,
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
          context.actions.dispatch(HILOS_CONTACTS_BLOCK_DELETE_ACTION, {
            id: captured.id,
            expectedTitle: captured.expectedTitle,
            expectedContactCount: captured.expectedContactCount,
          }),
        )
        if (generation === attempt && success) reset()
      } finally {
        // A late reply must not release or close a replacement window.
        if (generation === attempt) saving.set(false)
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
