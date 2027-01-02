import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  hilosSignalRowEditSource,
  hilosTableRowEditSource,
  type HilosRowEditSource,
} from '../../conflict/rowEditSession.js'
import { type ActionHandle } from '../../connection/actionLifecycle.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import {
  hilosI18nDeleteAnnounced,
  hilosI18nDeleteOpenWhenOffered,
  hilosI18nDeletePage,
} from './hilosI18nDeleteWindow.js'
import {
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
} from './hilosI18nLanguage.js'
import { type HilosI18nLanguageRow } from './hilosI18nLanguages.js'

/** Tracked delete actions of the language card and the languages table. */
export const HILOS_I18N_LANGUAGE_DELETE_ACTION = 'hilos_i18n_language_delete'
export const HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION =
  'hilos_i18n_language_row_delete'

/** The shared words of the delete controls and confirmation window. */
export const HILOS_I18N_LANGUAGE_DELETE_COPY = {
  open: 'Delete language',
  rowLabel: (nativeName: string) => `Delete language ${nativeName}`,
  title: (nativeName: string) => `Delete language · ${nativeName}`,
  body:
    'This language has no locales or names written by a person, and nobody has chosen it. ' +
    'Deleting it also removes the names that nobody has edited: ' +
    'country and language names written in it, and its own name in other languages.',
  note: "Once a locale, a manual name or a person's choice appears, deletion closes. You can switch the language off instead.",
  reasons: {
    default: 'Cannot delete: this is the default language.',
    chosen: 'Cannot delete: people have chosen this language.',
    locales: 'Cannot delete: the language has locales.',
    names: 'Cannot delete: names written by a person reference the language.',
  },
  cancel: 'Cancel',
  confirm: 'Delete',
  refusalTitle: "Couldn't delete the language",
  elsewhere: 'Deleted elsewhere.',
  changed: 'This language changed. Close this window and confirm again.',
} as const

/** What a language delete window reads: a languages-table row, or the card's projection of it. */
export type HilosI18nLanguageDeleteRow = Pick<
  HilosI18nLanguageRow,
  'languageId' | 'nativeName' | 'canDelete'
>

/** What the language delete window's body names, taken when it opens. */
export interface HilosI18nLanguageDeleteTarget {
  readonly languageId: number
  readonly nativeName: string
}

/**
 * Read the server's deletion hint, shared by a card summary and a table row.
 * The server checks the dependencies again when the action runs.
 *
 * @param source The live verdict, or null when the language has disappeared.
 */
export function hilosI18nLanguageDelete(
  source: Pick<HilosI18nLanguageRow, 'canDelete' | 'deleteReason'> | null,
): { disabled: boolean; reason: string | null } {
  return {
    disabled: source?.canDelete !== true,
    reason:
      source?.deleteReason == null
        ? null
        : HILOS_I18N_LANGUAGE_DELETE_COPY.reasons[source.deleteReason],
  }
}

/**
 * Read a table row's deletion hint with the server's own sentence. A row
 * carries the words the server wrote for its blocking dependency, so the
 * reason is taken as it came, never looked up in the copy by code; the card
 * summary keeps {@link hilosI18nLanguageDelete}.
 *
 * @param row The live row, or null when the language has disappeared.
 */
export function hilosI18nLanguageRowDelete(
  row: Pick<HilosI18nLanguageRow, 'canDelete' | 'deleteDisabledReason'> | null,
): { disabled: boolean; reason: string | null } {
  return {
    disabled: row?.canDelete !== true,
    reason: row?.deleteDisabledReason ?? null,
  }
}

/**
 * Bind deletion to the page's tracked dispatcher without changing local data.
 *
 * @param context The project's action lifecycle.
 * @param action The delete action of the page opening the window.
 */
export function createHilosI18nLanguageDelete(
  context: HilosI18nLanguageContext,
  action:
    | typeof HILOS_I18N_LANGUAGE_DELETE_ACTION
    | typeof HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
): { deleteLanguage(languageId: number): ActionHandle } {
  return {
    deleteLanguage: (languageId) =>
      context.actions.dispatch(action, { languageId }),
  }
}

/**
 * The language a delete window opens on from the languages table: the row
 * taken into the table's focus by its key, released when the window closes.
 *
 * @param controller The languages table holding the row live.
 */
export function hilosI18nLanguageDeleteSourceFromTable(
  controller: TableViewportController<HilosI18nLanguageRow>,
): HilosRowEditSource<HilosI18nLanguageDeleteRow> {
  return hilosTableRowEditSource(controller, (row) => row.rowKey)
}

/**
 * The language a delete window opens on from its card: the card's own
 * language, read from the page signal.
 *
 * @param card The live language card, null while there is none.
 */
export function hilosI18nLanguageDeleteSourceFromCard(
  card: ReadonlySignal<HilosI18nLanguageCard | null>,
): HilosRowEditSource<HilosI18nLanguageDeleteRow> {
  return hilosSignalRowEditSource(
    computedSignal(() => {
      const current = card.get()

      return current === null
        ? undefined
        : {
            languageId: current.languageId,
            nativeName: current.nativeName,
            canDelete: current.summary.canDelete,
          }
    }),
  )
}

/**
 * Create the confirmation of a language's deletion over the source its opener
 * hands in — the languages table or the language card. It opens only on a
 * language whose server hint offers deletion; once open, the hint does not
 * gate it. The language is gone when another one stands under the key, and
 * changed when its native name — what the body names — is not the same. The
 * view sends through `submit` with {@link createHilosI18nLanguageDelete} and
 * the action of its opener's page.
 *
 * @param context The project's page scopes.
 * @param source Where the language comes from.
 * @param deleted Called after the window's own deletion succeeded — the card goes to its list; nothing when absent.
 */
export function createHilosI18nLanguageDeleteWindow(
  context: HilosI18nLanguageContext,
  source: HilosRowEditSource<HilosI18nLanguageDeleteRow>,
  deleted?: () => void,
): HilosRowDelete<HilosI18nLanguageDeleteTarget> {
  return hilosI18nDeleteAnnounced(
    createHilosRowDelete<
      HilosI18nLanguageDeleteRow,
      HilosI18nLanguageDeleteTarget
    >({
      source: hilosI18nDeleteOpenWhenOffered(source),
      capture: (fresh) => ({
        languageId: fresh.languageId,
        nativeName: fresh.nativeName,
      }),
      sameTarget: (opened, live) => live.languageId === opened.languageId,
      unchanged: (opened, live) => live.nativeName === opened.nativeName,
      page: hilosI18nDeletePage(context),
      words: {
        deleted: HILOS_I18N_LANGUAGE_DELETE_COPY.elsewhere,
        changed: HILOS_I18N_LANGUAGE_DELETE_COPY.changed,
      },
    }),
    deleted,
  )
}
