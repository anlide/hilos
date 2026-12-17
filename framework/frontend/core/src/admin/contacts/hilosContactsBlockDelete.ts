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
 * The block the confirmation opened on, read from the admin Contacts state by
 * its id. A block without a title is not opened on: its body would name nothing.
 *
 * @param state Reactive admin `/hilos/contacts` state holding live blocks and contacts.
 */
function liveBlockSource(
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosRowEditSource<HilosAdminContactBlock> {
  const held = createSignal<number | null>(null)

  return {
    open(key) {
      const blockId = Number(key)
      if (!Number.isInteger(blockId) || blockId <= 0) return null
      const live = findLiveBlock(state.get().blocks, blockId)
      if (live === undefined || live.title.trim() === '') return null
      held.set(blockId)

      return live
    },
    live: computedSignal(() => {
      const blockId = held.get()

      return blockId === null
        ? undefined
        : findLiveBlock(state.get().blocks, blockId)
    }),
    close() {
      held.set(null)
    },
  }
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
  const remove = createHilosRowDelete<
    HilosAdminContactBlock,
    HilosContactsBlockDeleteTarget
  >({
    source: liveBlockSource(state),
    capture: (live) => ({
      id: live.id,
      expectedTitle: live.title,
      expectedContactCount: live.contacts.length,
    }),
    unchanged: (captured, live) =>
      live.title === captured.expectedTitle &&
      live.contacts.length === captured.expectedContactCount,
    // Away from `/hilos/contacts` the state reads as loading too.
    ready: computedSignal(() => !state.get().loading),
    page: { get: () => context.scopes.page() },
    words: {
      deleted: HILOS_CONTACTS_BLOCK_DELETE_COPY.deleted,
      changed: HILOS_CONTACTS_BLOCK_DELETE_COPY.changed,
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
    open(blockId) {
      remove.open(String(blockId))
    },
    submit: (run) =>
      remove.submit(
        (captured) =>
          context.actions.dispatch(HILOS_CONTACTS_BLOCK_DELETE_ACTION, {
            id: captured.id,
            expectedTitle: captured.expectedTitle,
            expectedContactCount: captured.expectedContactCount,
          }),
        run,
      ),
    close: () => remove.close(),
    dispose: () => remove.dispose(),
  }
}
