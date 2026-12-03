// The database retention window of the Change Log Overview over the shared
// row-edit session (conflict/rowEditSession.ts): the Overview's page data is
// the live row — there is no table to take it into focus from. What is the
// window's own and the same in every view layer lives here: the write of the
// term, the check that the term is one the window offers, and the words about
// a term changed elsewhere. The server judges the term; the window only sends.
import { type ActionHandle } from '../../connection/actionLifecycle.js'
import {
  createHilosRowEdit,
  hilosSignalRowEditSource,
  type HilosTrackedRowEdit,
} from '../../conflict/rowEditSession.js'
import { HIDDEN_VALUE, type Hideable } from '../../state/hiddenValue.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'
import { hiddenAsWord } from '../../state/viewMode.js'
import {
  changeLogRetentionLabel,
  isChangeLogRetentionMonths,
  type HilosChangeLogOverview,
  type HilosChangeLogRetentionMonths,
} from './hilosChangeLogOverview.js'
import { type HilosChangeLogReceiptContext } from './hilosChangeLogReceipt.js'

/** The Overview page action that sets the database retention term. */
export const CHANGE_LOG_RETENTION_SET_ACTION = 'hilos_change_log_retention_set'

/** The retention write of the Overview page. */
export interface HilosChangeLogRetentionActions {
  /**
   * Send the term the journal stays in the database for.
   *
   * @param retentionMonths The term in months, zero for forever.
   */
  sendRetentionSet(retentionMonths: HilosChangeLogRetentionMonths): ActionHandle
}

/** The one field the window edits: the term, hidden from a viewer. */
export interface HilosChangeLogRetentionEditFields {
  retentionMonths: Hideable<HilosChangeLogRetentionMonths>
}

/** The Overview's page data once it carries the term. */
export type HilosChangeLogRetentionRow = HilosChangeLogOverview & {
  retentionMonths: Hideable<HilosChangeLogRetentionMonths>
}

/**
 * Dispatch the retention write over the project's action lifecycle.
 *
 * @param context The action lifecycle the write dispatches over.
 */
export function createHilosChangeLogRetentionActions(
  context: Pick<HilosChangeLogReceiptContext, 'actions'>,
): HilosChangeLogRetentionActions {
  return {
    sendRetentionSet(retentionMonths) {
      return context.actions.dispatch(CHANGE_LOG_RETENTION_SET_ACTION, {
        retentionMonths,
      })
    },
  }
}

/**
 * Create the retention window over the Overview's page data.
 *
 * @param overview The Overview's page data, null until it arrives.
 * @param actions The retention write.
 */
export function createHilosChangeLogRetentionEdit(
  overview: ReadonlySignal<HilosChangeLogOverview | null>,
  actions: HilosChangeLogRetentionActions,
): HilosTrackedRowEdit<
  HilosChangeLogRetentionRow,
  HilosChangeLogRetentionEditFields
> {
  // Page data without the term has nothing for the window to open on.
  const row = computedSignal<HilosChangeLogRetentionRow | undefined>(() => {
    const current = overview.get()

    return current?.retentionMonths === undefined
      ? undefined
      : (current as HilosChangeLogRetentionRow)
  })
  const edit = createHilosRowEdit<
    HilosChangeLogRetentionRow,
    HilosChangeLogRetentionEditFields
  >(hilosSignalRowEditSource(row), {
    initial: { retentionMonths: HIDDEN_VALUE },
    fields: (live) => ({ retentionMonths: live.retentionMonths }),
    valid: (form) => isChangeLogRetentionMonths(form.retentionMonths),
    notice: {
      conflict: (state) => {
        const incoming = state.fields.retentionMonths.incoming

        return `Changed elsewhere to "${isChangeLogRetentionMonths(incoming) ? changeLogRetentionLabel(incoming) : hiddenAsWord(incoming)}".`
      },
    },
  })

  return {
    ...edit,
    save: (run) =>
      edit.save((draft) =>
        isChangeLogRetentionMonths(draft.retentionMonths)
          ? run(actions.sendRetentionSet(draft.retentionMonths))
          : Promise.resolve(false),
      ),
  }
}
