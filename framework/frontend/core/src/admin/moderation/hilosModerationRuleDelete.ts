import { createHilosRowDelete } from '../../conflict/rowDelete.js'
import {
  hilosTableRowEditSource,
  type HilosActionRun,
  type HilosRowEditSource,
} from '../../conflict/rowEditSession.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'
import { type HilosModerationKindRow } from './hilosModeration.js'
import { type HilosModerationRulesContext } from './hilosModerationRuleAdd.js'
import {
  type HilosModerationRuleRow,
  type HilosModerationRules,
} from './hilosModerationRules.js'

/** Tracked page action for deleting the exact rule shown for confirmation. */
export const HILOS_MODERATION_RULE_DELETE_ACTION =
  'hilos_moderation_rule_delete'

/** Words shared by the rule deletion window and its opener. */
export const HILOS_MODERATION_RULE_DELETE_COPY = {
  open: 'Delete rule',
  title: 'Delete rule',
  confirm: 'Delete',
  cancel: 'Cancel',
  refusalTitle: "Couldn't delete the rule",
  body: (title: string) => `This permanently removes the rule from ${title}.`,
  deleted: 'The rule no longer exists.',
  changed: 'The rule changed. Close this window and confirm again.',
} as const

/** The identity and exact text captured when the confirmation opens. */
export type HilosModerationRuleDeleteTarget = {
  id: number
  kind: string
  title: string
  expectedRule: string
}

/** A confirmation bound to one page scope, kind and focused rule. */
export interface HilosModerationRuleDelete {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<HilosModerationRuleDeleteTarget | null>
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
  open(rowKey: string): void
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

/**
 * Follow a rule through the table's focus without an edit or merge session.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param kind The kind delivered for the current rules page.
 * @param rules The rules window and its provenance.
 */
export function createHilosModerationRuleDelete(
  context: HilosModerationRulesContext,
  kind: ReadonlySignal<HilosModerationKindRow | null>,
  rules: HilosModerationRules,
): HilosModerationRuleDelete {
  const focus = hilosTableRowEditSource(rules.controller, (row) =>
    String(row.id),
  )
  // A rule opens only on the rules page, under a delivered kind, from a window
  // delivered for that kind — and only a rule of that kind.
  const source: HilosRowEditSource<HilosModerationRuleRow> = {
    open(rowKey) {
      const currentKind = kind.get()
      if (
        context.scopes.page()?.key !== HilosPages.MODERATION_KIND_RULES ||
        currentKind === null ||
        currentKind.kind === '' ||
        !rules.current.get()
      )
        return null
      const fresh = focus.open(rowKey)
      if (fresh === null) return null
      if (
        !Number.isInteger(fresh.id) ||
        fresh.id <= 0 ||
        fresh.kind !== currentKind.kind ||
        !rules.current.get()
      ) {
        focus.close()
        return null
      }

      return fresh
    },
    live: focus.live,
    close: () => focus.close(),
  }
  const kindKey = computedSignal(() => kind.get()?.kind)
  const remove = createHilosRowDelete<
    HilosModerationRuleRow,
    HilosModerationRuleDeleteTarget
  >({
    source,
    capture: (fresh) => ({
      id: fresh.id,
      kind: fresh.kind,
      // The source opens only under a delivered kind.
      title: kind.get()!.title,
      expectedRule: fresh.rule,
    }),
    sameTarget: (captured, live) =>
      live.id === captured.id && live.kind === captured.kind,
    unchanged: (captured, live) => live.rule === captured.expectedRule,
    // A new page scope or another kind closes the window; a renamed kind does not.
    page: computedSignal(() => ({
      scope: context.scopes.page(),
      kind: kindKey.get(),
    })),
    words: {
      deleted: HILOS_MODERATION_RULE_DELETE_COPY.deleted,
      changed: HILOS_MODERATION_RULE_DELETE_COPY.changed,
    },
  })
  // A rules window no longer delivered for this page and kind keeps the red
  // button off without a notice; the window still judges its rule meanwhile,
  // and its own deletion in flight holds the button as the machine does.
  const submitAvailable = computedSignal(
    () =>
      remove.submitAvailable.get() &&
      (remove.saving.get() || rules.current.get()),
  )
  const canSubmit = computedSignal(
    () => submitAvailable.get() && !remove.saving.get(),
  )

  return {
    openState: remove.openState,
    target: remove.target,
    saving: remove.saving,
    submitAvailable,
    canSubmit,
    notice: remove.notice,
    start: () => remove.start(),
    open(rowKey) {
      remove.open(rowKey)
    },
    async submit(run) {
      if (!canSubmit.get()) return
      await remove.submit(
        (captured) =>
          context.actions.dispatch(HILOS_MODERATION_RULE_DELETE_ACTION, {
            id: captured.id,
            kind: captured.kind,
            expectedRule: captured.expectedRule,
          }),
        run,
      )
    },
    close: () => remove.close(),
    dispose: () => remove.dispose(),
  }
}
