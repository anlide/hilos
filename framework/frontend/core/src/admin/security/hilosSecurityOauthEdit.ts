// The OAuth provider page's edit window over the core row-edit session
// (conflict/rowEditSession.ts): one field of one provider on its configuration
// page (HilosSecurityOauthProviderPage), in the three view layers. What is the
// window's own and the same in every view layer lives here: the words about the
// other side and the send.
import {
  createHilosRowEdit,
  hilosTableRowEditSource,
  type HilosTrackedRowEdit,
} from '../../conflict/rowEditSession.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import {
  type HilosOAuthFieldRow,
  type HilosSecurityOauthActions,
} from './hilosSecurityOauth.js'

/** The one field a provider field's window edits. */
export interface HilosOauthProviderFieldEditFields {
  value: string
}

/**
 * The effective value of an ordinary provider field, as the notice says it:
 * nothing reads as a dash.
 *
 * @param value The field's effective value.
 */
export function hilosOauthFieldDisplayValue(value: string | null): string {
  return value === null || value === '' ? '—' : value
}

/**
 * Create a provider field's edit window over the provider fields table.
 *
 * @param controller The provider fields table whose row the window edits.
 * @param actions The OAuth writes.
 */
export function createHilosOauthProviderFieldEdit(
  controller: TableViewportController<HilosOAuthFieldRow>,
  actions: HilosSecurityOauthActions,
): HilosTrackedRowEdit<HilosOAuthFieldRow, HilosOauthProviderFieldEditFields> {
  const edit = createHilosRowEdit<
    HilosOAuthFieldRow,
    HilosOauthProviderFieldEditFields
  >(
    hilosTableRowEditSource(controller, (row) => row.key),
    {
      initial: { value: '' },
      fields: (row) => ({ value: row.value ?? '' }),
      notice: {
        conflict: (_state, live) =>
          live === undefined
            ? ''
            : `Changed elsewhere to "${hilosOauthFieldDisplayValue(live.value)}".`,
      },
    },
  )

  return {
    ...edit,
    save: (run) =>
      edit.save((draft, row) =>
        run(actions.sendProviderSet(row.providerKey, row.field, draft.value)),
      ),
  }
}
