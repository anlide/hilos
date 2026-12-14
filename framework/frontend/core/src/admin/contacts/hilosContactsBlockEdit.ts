import {
  createHilosRowEdit,
  type HilosActionRun,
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
import {
  type HilosAdminContactBlock,
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
} from './hilosContactsAdmin.js'

/** Tracked page action for replacing a contact block heading and description. */
export const HILOS_CONTACTS_BLOCK_UPDATE_ACTION = 'hilos_contacts_block_update'

/** Words shared by the contact block edit window and its opener. */
export const HILOS_CONTACTS_BLOCK_EDIT_COPY = {
  open: 'Edit',
  openForBlock: (title: string) => `Edit block ${title}`,
  title: 'Edit block',
  titleLabel: 'Title',
  descriptionLabel: 'Description',
  descriptionHint: 'Optional single line shown under the heading.',
  save: 'Save',
  cancel: 'Cancel',
  refusalTitle: "Couldn't save the block",
  changed: (field: string, value: string) =>
    `${field} changed elsewhere to "${value}".`,
} as const

/** Title and description as the window shows them; a missing description is an empty field. */
type BlockFields = {
  title: string
  description: string
}

const FIELD_LABEL = {
  title: HILOS_CONTACTS_BLOCK_EDIT_COPY.titleLabel,
  description: HILOS_CONTACTS_BLOCK_EDIT_COPY.descriptionLabel,
} as const

/** A tracked edit of one contact block, bound to the `/hilos/contacts` scope it opened on. */
export interface HilosContactsBlockEdit extends Omit<
  HilosTrackedRowEdit<HilosAdminContactBlock, BlockFields>,
  'open'
> {
  /** Open on the live block, or refuse a stale scope, a load, or an unknown id. */
  open(blockId: number): boolean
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
 * The description the wire carries: an empty field clears the stored line.
 *
 * @param description Description as the field shows it.
 */
function descriptionOnWire(description: string): string | null {
  return description === '' ? null : description
}

/**
 * Edit one contact block through the standard row session over `state.blocks`.
 *
 * The expected pair is the live row the save just judged. A load, and a scope
 * that is no longer this page, do not count as deletion. A viewer and a
 * view-only takeover do not send.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param state Reactive admin `/hilos/contacts` state holding live blocks.
 */
export function createHilosContactsBlockEdit(
  context: HilosContactsAdminContext,
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosContactsBlockEdit {
  const heldId = createSignal<number | null>(null)
  const remembered = createSignal<HilosAdminContactBlock | undefined>(undefined)
  let openedScope: Scope | undefined
  let teardown: Unsubscribe[] = []
  const mayWrite = computedSignal(
    () => hilosAdminAccess.get() === 'full' && !hilosTakeoverViewOnly.get(),
  )

  const source: HilosRowEditSource<HilosAdminContactBlock> = {
    open(key) {
      const blockId = Number(key)
      const scope = context.scopes.page()
      const current = state.get()
      if (
        scope?.key !== HilosPages.CONTACTS ||
        current.loading ||
        !Number.isInteger(blockId) ||
        blockId <= 0
      ) {
        return null
      }
      const live = findLiveBlock(current.blocks, blockId)
      if (live === undefined) return null
      openedScope = scope
      heldId.set(live.id)
      remembered.set(live)
      return live
    },
    live: computedSignal(() => {
      const id = heldId.get()
      if (id === null) return undefined
      const current = state.get()
      if (current.loading) {
        const kept = remembered.get()
        return kept !== undefined && kept.id === id ? kept : undefined
      }
      return findLiveBlock(current.blocks, id)
    }),
    close() {
      heldId.set(null)
      remembered.set(undefined)
      openedScope = undefined
    },
  }
  const edit = createHilosRowEdit<HilosAdminContactBlock, BlockFields>(source, {
    initial: { title: '', description: '' },
    fields: (row) => ({
      title: row.title,
      description: row.description ?? '',
    }),
    valid: (form) => form.title.trim() !== '',
    notice: {
      conflict: (verdict) =>
        (verdict.notice?.fields ?? [])
          .map((field) =>
            HILOS_CONTACTS_BLOCK_EDIT_COPY.changed(
              FIELD_LABEL[field],
              verdict.fields[field].incoming,
            ),
          )
          .join(' '),
    },
  })

  return {
    ...edit,
    canSave: computedSignal(() => mayWrite.get() && edit.canSave.get()),
    saveAvailable: computedSignal(
      () => mayWrite.get() && edit.saveAvailable.get(),
    ),
    open(blockId) {
      if (edit.saving.get()) return false
      edit.close()
      return edit.open(String(blockId))
    },
    save(run: HilosActionRun) {
      if (!mayWrite.get()) return Promise.resolve()
      return edit.save((draft) => {
        const live = source.live.get()
        if (live === undefined) return Promise.resolve(false)
        return run(
          context.actions.dispatch(HILOS_CONTACTS_BLOCK_UPDATE_ACTION, {
            id: live.id,
            title: draft.title,
            description: descriptionOnWire(draft.description),
            expectedTitle: live.title,
            expectedDescription: live.description,
          }),
        )
      })
    },
    close() {
      if (!edit.saving.get()) edit.close()
    },
    start() {
      if (teardown.length > 0) return
      if (edit.opened.get() && openedScope !== context.scopes.page()) {
        edit.close()
      }
      teardown = [
        subscribeSignal({ get: () => context.scopes.page() }, edit.close),
        subscribeSignal(state, (current) => {
          const id = heldId.get()
          if (id === null || current.loading) return
          remembered.set(findLiveBlock(current.blocks, id))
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
