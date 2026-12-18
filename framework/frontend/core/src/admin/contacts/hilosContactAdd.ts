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
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
  type HilosContactTypeOption,
} from './hilosContactsAdmin.js'

/** Tracked page action for adding a contact to an existing block. */
export const HILOS_CONTACT_ADD_ACTION = 'hilos_contact_add'

/** Words shared by the Add contact modal and its block opener button. */
export const HILOS_CONTACT_ADD_COPY = {
  title: 'Add contact',
  openLabel: 'Add contact',
  typeLabel: 'Type',
  labelLabel: 'Label',
  labelHint: 'Optional. If left empty, the value itself is shown as the link.',
  valueLabel: 'Value',
  blockLabel: 'Block',
  deletedBlockLabel: 'Deleted block',
  deletedBlockNotice:
    'The selected block was deleted. Choose another block to add this contact.',
  submitLabel: 'Add contact',
  cancelLabel: 'Cancel',
  detailsTitle: "Couldn't add the contact",
} as const

/** Editable form draft held by an open Add contact dialog. */
export interface HilosContactAddDraft {
  /** Selected owning contact block id, or null while the dialog is closed. */
  readonly blockId: number | null
  /** Selected closed contact type key (`email`, `phone`, etc.). */
  readonly type: string
  /** Raw optional label entered by the administrator. */
  readonly label: string
  /** Raw contact value entered by the administrator. */
  readonly value: string
}

/** Add-contact modal controller bound to the active `/hilos/contacts` page scope. */
export interface HilosContactAdd {
  readonly openState: ReadonlySignal<boolean>
  readonly draft: ReadonlySignal<HilosContactAddDraft>
  readonly selectedType: ReadonlySignal<HilosContactTypeOption | null>
  readonly selectedBlockExists: ReadonlySignal<boolean>
  readonly dirty: ReadonlySignal<boolean>
  readonly saving: ReadonlySignal<boolean>
  /** Fit to submit regardless of a request in flight: the submit button's look. */
  readonly submitAvailable: ReadonlySignal<boolean>
  /** Fit to submit with no request in flight: the submit handler's guard. */
  readonly canSubmit: ReadonlySignal<boolean>
  start(): void
  open(blockId: number): void
  setType(type: string): void
  setLabel(label: string): void
  setValue(value: string): void
  setBlockId(blockId: number): void
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

const EMPTY_DRAFT: HilosContactAddDraft = {
  blockId: null,
  type: '',
  label: '',
  value: '',
}

const DEFAULT_CONTACT_TYPE = 'email'

/**
 * Create a contact without row-edit merging: new contacts receive a server-assigned
 * id and all format validation stays on the server.
 *
 * @param context The project's page scopes and tracked action lifecycle.
 * @param state Reactive admin `/hilos/contacts` state providing live blocks and types.
 */
export function createHilosContactAdd(
  context: HilosContactsAdminContext,
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosContactAdd {
  const openState = createSignal(false)
  const draft = createSignal<HilosContactAddDraft>(EMPTY_DRAFT)
  const openedDraft = createSignal<HilosContactAddDraft | null>(null)
  const saving = createSignal(false)
  let openedScope: Scope | undefined
  let generation = 0
  let teardown: Unsubscribe[] = []

  const selectedType = computedSignal((): HilosContactTypeOption | null => {
    const types = state.get().contactTypes
    if (types.length === 0) return null
    const currentType = draft.get().type
    return types.find((option) => option.key === currentType) ?? types[0]!
  })

  const selectedBlockExists = computedSignal((): boolean => {
    const blockId = draft.get().blockId
    if (blockId === null) return false
    return state.get().blocks.some((block) => block.id === blockId)
  })

  const dirty = computedSignal((): boolean => {
    const initial = openedDraft.get()
    if (!openState.get() || initial === null) return false
    const current = draft.get()
    return (
      current.blockId !== initial.blockId ||
      current.type !== initial.type ||
      current.label !== initial.label ||
      current.value !== initial.value
    )
  })

  const submitAvailable = computedSignal((): boolean => {
    const current = draft.get()
    return (
      openState.get() &&
      openedScope === context.scopes.page() &&
      openedScope?.key === HilosPages.CONTACTS &&
      !state.get().loading &&
      selectedBlockExists.get() &&
      current.type !== '' &&
      current.value.trim() !== ''
    )
  })

  const canSubmit = computedSignal(
    (): boolean => submitAvailable.get() && !saving.get(),
  )

  function reset(): void {
    generation++
    openedScope = undefined
    openState.set(false)
    openedDraft.set(null)
    draft.set(EMPTY_DRAFT)
    saving.set(false)
  }

  return {
    openState,
    draft,
    selectedType,
    selectedBlockExists,
    dirty,
    saving,
    submitAvailable,
    canSubmit,
    start() {
      if (teardown.length > 0) return
      if (openState.get() && openedScope !== context.scopes.page()) {
        reset()
      }
      teardown = [subscribeSignal({ get: () => context.scopes.page() }, reset)]
    },
    open(blockId) {
      if (saving.get()) return
      const scope = context.scopes.page()
      const current = state.get()
      if (
        scope?.key !== HilosPages.CONTACTS ||
        current.loading ||
        !current.blocks.some((block) => block.id === blockId)
      ) {
        return
      }
      reset()
      openedScope = scope
      const initial: HilosContactAddDraft = {
        blockId,
        type: current.contactTypes[0]?.key ?? DEFAULT_CONTACT_TYPE,
        label: '',
        value: '',
      }
      openedDraft.set(initial)
      draft.set(initial)
      openState.set(true)
    },
    setType(type) {
      if (!openState.get() || saving.get()) return
      draft.set({ ...draft.get(), type })
    },
    setLabel(label) {
      if (!openState.get() || saving.get()) return
      draft.set({ ...draft.get(), label })
    },
    setValue(value) {
      if (!openState.get() || saving.get()) return
      draft.set({ ...draft.get(), value })
    },
    setBlockId(blockId) {
      if (!openState.get() || saving.get()) return
      draft.set({ ...draft.get(), blockId })
    },
    async submit(run) {
      if (!canSubmit.get()) return
      const current = draft.get()
      if (current.blockId === null) return
      const attempt = generation
      saving.set(true)
      try {
        const success = await run(
          context.actions.dispatch(HILOS_CONTACT_ADD_ACTION, {
            blockId: current.blockId,
            type: current.type,
            label: current.label === '' ? null : current.label,
            value: current.value,
          }),
        )
        if (generation === attempt && success) reset()
      } finally {
        // An old reply must not release or close a replacement session.
        if (generation === attempt) saving.set(false)
      }
    },
    close() {
      // A save in flight does not hold the window: a page change closes it,
      // and its reply belongs to this opening only.
      reset()
    },
    dispose() {
      for (const off of teardown.splice(0)) off()
      reset()
    },
  }
}
