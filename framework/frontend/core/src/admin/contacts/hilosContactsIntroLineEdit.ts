import {
  createHilosRowEdit,
  hilosSignalRowEditSource,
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
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
} from './hilosContactsAdmin.js'

/** Tracked page action for replacing the public Contacts intro line. */
export const HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION =
  'hilos_contacts_intro_line_update'

/** Words shared by the intro line window and its opener. */
export const HILOS_CONTACTS_INTRO_LINE_EDIT_COPY = {
  open: 'Edit',
  title: 'Edit intro line',
  label: 'Intro line',
  cancel: 'Cancel',
  refusalTitle: "Couldn't save the intro line",
  changed: (introLine: string) => `Changed elsewhere to "${introLine}".`,
} as const

type IntroLineFields = { introLine: string }

/** The page-scoped edit of the public Contacts intro line. */
export type HilosContactsIntroLineEdit = Omit<
  HilosTrackedRowEdit<string, IntroLineFields>,
  'open'
> & { open(): boolean }

/**
 * Follow the intro line through the normal page subscription and row merge.
 * A temporary load keeps the last live value in the window but blocks saving.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param state The reactive admin Contacts page state.
 */
export function createHilosContactsIntroLineEdit(
  context: HilosContactsAdminContext,
  state: ReadonlySignal<HilosAdminContactsState>,
): HilosContactsIntroLineEdit {
  const page = { get: () => context.scopes.page() }
  const remembered = createSignal<string | undefined>(undefined)
  let openedScope: Scope | undefined
  let teardown: Unsubscribe[] = []

  const currentLine = computedSignal(() => {
    const current = state.get()
    return page.get()?.key === HilosPages.CONTACTS && !current.loading
      ? current.introLine
      : undefined
  })
  const live = computedSignal(() => currentLine.get() ?? remembered.get())
  const source = {
    ...hilosSignalRowEditSource(live),
    close() {
      openedScope = undefined
      remembered.set(undefined)
    },
  }
  const edit = createHilosRowEdit<string, IntroLineFields>(source, {
    initial: { introLine: '' },
    fields: (introLine) => ({ introLine }),
    notice: {
      conflict: (verdict) =>
        HILOS_CONTACTS_INTRO_LINE_EDIT_COPY.changed(
          verdict.fields.introLine.incoming,
        ),
    },
  })
  const writable = computedSignal(
    () =>
      hilosAdminAccess.get() === 'full' &&
      !hilosTakeoverViewOnly.get() &&
      page.get() === openedScope &&
      currentLine.get() !== undefined,
  )
  const canSave = computedSignal(() => edit.canSave.get() && writable.get())

  return {
    ...edit,
    canSave,
    saveAvailable: computedSignal(
      () => edit.saveAvailable.get() && writable.get(),
    ),
    open() {
      const line = currentLine.get()
      if (edit.opened.get() || line === undefined) return false
      openedScope = page.get()
      remembered.set(line)
      return edit.open()
    },
    save(run) {
      if (!canSave.get()) return Promise.resolve()
      // The merge permits this dirty draft once incoming is the accepted baseline.
      const expectedIntroLine = edit.state.get().fields.introLine.incoming
      return edit.save(({ introLine }) =>
        run(
          context.actions.dispatch(HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION, {
            introLine,
            expectedIntroLine,
          }),
        ),
      )
    },
    close() {
      if (!edit.saving.get()) edit.close()
    },
    start() {
      if (teardown.length > 0) return
      if (edit.opened.get() && openedScope !== page.get()) edit.close()
      teardown = [
        subscribeSignal(page, edit.close),
        subscribeSignal(currentLine, (line) => {
          if (
            line !== undefined &&
            edit.opened.get() &&
            openedScope === page.get()
          ) {
            remembered.set(line)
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
