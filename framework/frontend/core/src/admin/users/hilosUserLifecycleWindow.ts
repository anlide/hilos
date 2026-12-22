import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  type HilosActionRun,
  type HilosRowEditSource,
} from '../../conflict/rowEditSession.js'
import { hilosAdminAccess } from '../../session/adminAccess.js'
import { type HilosAccountStanding } from '../../session/sessionScope.js'
import { isHiddenValue, type Hideable } from '../../state/hiddenValue.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../../state/signal.js'
import {
  HILOS_USER_LIFECYCLE_COPY,
  hilosUserLifecyclePrompt,
  hilosUserLifecyclePromptOffered,
  hilosUserLifecycleSections,
  submitHilosUserLifecycle,
  type HilosUserDetailRow,
  type HilosUserLifecycle,
  type HilosUserLifecycleChoice,
  type HilosUserLifecyclePrompt,
  type HilosUsersContext,
} from './hilosUsers.js'

/** The operation and the facts named by its confirmation when it opened. */
export interface HilosUserLifecycleWindowTarget {
  readonly userId: number
  readonly choice: HilosUserLifecycleChoice
  readonly prompt: HilosUserLifecyclePrompt
  readonly name: HilosUserDetailRow['name']
  readonly graceDays: Hideable<number> | null
}

/** One confirmation over the live account card. */
export interface HilosUserLifecycleWindow extends Omit<
  HilosRowDelete<HilosUserLifecycleWindowTarget>,
  'open' | 'submit'
> {
  open(choice: HilosUserLifecycleChoice): boolean
  submit(run: HilosActionRun): Promise<void>
}

/** Keep a shown value comparable when view mode masks the live value. */
function sameShownHideable<T>(shown: Hideable<T>, live: Hideable<T>): boolean {
  return (
    Object.is(shown, live) ||
    (hilosAdminAccess.get() !== 'full' && isHiddenValue(live))
  )
}

/**
 * Confirm a lifecycle choice while watching the facts named by the window.
 *
 * @param context The account card's page scope.
 * @param detail The live account card row.
 * @param lifecycle The card's settings, identity, and tracked actions.
 * @param standing The live verdict on the account.
 * @param now The current epoch milliseconds used to present the lifecycle rows.
 */
export function createHilosUserLifecycleWindow(
  context: Pick<HilosUsersContext, 'scopes'>,
  detail: ReadonlySignal<HilosUserDetailRow | undefined>,
  lifecycle: HilosUserLifecycle,
  standing: ReadonlySignal<HilosAccountStanding | null>,
  now: () => number,
): HilosUserLifecycleWindow {
  const held = createSignal<HilosUserLifecycleChoice | null>(null)

  function read(choice: HilosUserLifecycleChoice) {
    const row = detail.get()
    if (row === undefined) return undefined
    const graceDays = lifecycle.graceDays.get()
    return {
      detail: row,
      prompt: hilosUserLifecyclePrompt(row, choice, graceDays),
      graceDays,
      sections: hilosUserLifecycleSections(
        row,
        lifecycle.currentUserId.get(),
        graceDays,
        now(),
        standing.get(),
      ),
    }
  }

  const source: HilosRowEditSource<NonNullable<ReturnType<typeof read>>> = {
    open(key) {
      // Only the typed window opener supplies this key.
      const choice = key as HilosUserLifecycleChoice
      const live = read(choice)
      if (live === undefined) return null
      held.set(choice)
      return live
    },
    live: computedSignal(() => {
      const choice = held.get()
      return choice === null ? undefined : read(choice)
    }),
    close: () => held.set(null),
  }
  const window = createHilosRowDelete({
    source,
    capture: ({
      detail,
      prompt,
      graceDays,
    }): HilosUserLifecycleWindowTarget => ({
      userId: detail.id,
      choice: prompt.choice,
      prompt,
      name: detail.name,
      graceDays,
    }),
    sameTarget: (opened, live) => opened.userId === live.detail.id,
    offered: ({ prompt, detail, sections }) =>
      hilosUserLifecyclePromptOffered(prompt, detail, sections),
    unchanged: (opened, live) =>
      sameShownHideable(opened.name, live.detail.name) &&
      (opened.choice !== 'delete' ||
        sameShownHideable(opened.graceDays, live.graceDays)),
    page: { get: () => context.scopes.page() },
    words: {
      deleted: HILOS_USER_LIFECYCLE_COPY.actionUnavailable,
      changed: HILOS_USER_LIFECYCLE_COPY.actionChanged,
    },
  })

  return {
    ...window,
    open: (choice) => window.open(choice),
    submit: (run) =>
      window.submit(
        ({ prompt }) => submitHilosUserLifecycle(lifecycle, prompt),
        run,
      ),
  }
}
