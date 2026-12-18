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
import { type HilosContactsAdminContext } from './hilosContactsAdmin.js'

/** Tracked page action for adding a contact block. */
export const HILOS_CONTACTS_BLOCK_ADD_ACTION = 'hilos_contacts_block_add'

/** Words shared by the block creation form and its opener. */
export const HILOS_CONTACTS_BLOCK_ADD_COPY = {
  open: 'Add block',
  title: 'Add block',
  titleLabel: 'Title',
  descriptionLabel: 'Description',
  descriptionHint: 'Optional single line shown under the heading.',
  save: 'Save',
  cancel: 'Cancel',
  refusalTitle: "Couldn't add the block",
} as const

/** A contact block creation session bound to the `/hilos/contacts` page scope it opened on. */
export interface HilosContactsBlockAdd {
  readonly openState: ReadonlySignal<boolean>
  readonly title: ReadonlySignal<string>
  readonly description: ReadonlySignal<string>
  readonly dirty: ReadonlySignal<boolean>
  readonly saving: ReadonlySignal<boolean>
  /** Fit to submit regardless of a request in flight: the Save button's look. */
  readonly submitAvailable: ReadonlySignal<boolean>
  /** Fit to submit with no request in flight: the submit handler's guard. */
  readonly canSubmit: ReadonlySignal<boolean>
  start(): void
  open(): void
  setTitle(value: string): void
  setDescription(value: string): void
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

/**
 * Create a contact block without holding a second copy of the live block list.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param loading Whether the admin Contacts page has not received its first snapshot yet.
 */
export function createHilosContactsBlockAdd(
  context: HilosContactsAdminContext,
  loading: ReadonlySignal<boolean>,
): HilosContactsBlockAdd {
  const openState = createSignal(false)
  const title = createSignal('')
  const description = createSignal('')
  const saving = createSignal(false)
  const dirty = computedSignal(
    () => title.get() !== '' || description.get() !== '',
  )
  let openedScope: Scope | undefined
  let generation = 0
  let teardown: Unsubscribe[] = []

  const submitAvailable = computedSignal(
    () =>
      openState.get() &&
      openedScope === context.scopes.page() &&
      openedScope?.key === HilosPages.CONTACTS &&
      !loading.get() &&
      title.get().trim() !== '',
  )
  const canSubmit = computedSignal(() => submitAvailable.get() && !saving.get())

  function reset(): void {
    generation++
    openedScope = undefined
    openState.set(false)
    title.set('')
    description.set('')
    saving.set(false)
  }

  return {
    openState,
    title,
    description,
    dirty,
    saving,
    submitAvailable,
    canSubmit,
    start() {
      if (teardown.length > 0) return
      if (openState.get() && openedScope !== context.scopes.page()) reset()
      teardown = [subscribeSignal({ get: () => context.scopes.page() }, reset)]
    },
    open() {
      if (saving.get()) return
      const scope = context.scopes.page()
      if (scope?.key !== HilosPages.CONTACTS || loading.get()) return
      reset()
      openedScope = scope
      openState.set(true)
    },
    setTitle(value) {
      if (openState.get() && !saving.get()) title.set(value)
    },
    setDescription(value) {
      if (openState.get() && !saving.get()) description.set(value)
    },
    async submit(run) {
      if (!canSubmit.get()) return
      const rawTitle = title.get()
      const rawDescription = description.get()
      const attempt = generation
      saving.set(true)
      try {
        const success = await run(
          context.actions.dispatch(HILOS_CONTACTS_BLOCK_ADD_ACTION, {
            title: rawTitle,
            description: rawDescription === '' ? null : rawDescription,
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
