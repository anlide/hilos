import { type ActionHandle } from '../../connection/actionLifecycle.js'
import { type ReadonlySignal } from '../../state/signal.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import {
  type HilosI18nCountryCard,
  type HilosI18nCountryContext,
} from './hilosI18nCountry.js'
import {
  createHilosI18nNameDeleteWindow,
  type HilosI18nNameDeleteWindow,
} from './hilosI18nDeleteWindow.js'
import { type HilosI18nNameRow } from './hilosI18nNames.js'

/** Tracked actions of the country names page. */
export const HILOS_I18N_COUNTRY_NAME_DELETE_ACTION =
  'hilos_i18n_country_name_delete'
export const HILOS_I18N_COUNTRY_NAME_OVERRIDE_DELETE_ACTION =
  'hilos_i18n_country_name_override_delete'

/** The coordinates and literal value confirmed when the window opens. */
export type HilosI18nCountryNameDeleteTarget = {
  readonly countryId: number
  readonly inLanguageId: number
  readonly nameId: number
  readonly countryCode: string
  readonly countryName: string
  readonly inLanguageCode: string
  readonly inLanguageNativeName: string
  readonly expectedName: string
} & (
  | {
      readonly kind: 'base'
      readonly localeCode?: never
      readonly localeId?: never
    }
  | {
      readonly kind: 'override'
      readonly localeCode: string
      readonly localeId: number
    }
)

/** Shared English copy for the controls and the two confirmation views. */
export const HILOS_I18N_COUNTRY_NAME_DELETE_COPY = {
  baseLabel: (nativeName: string) => `Delete country name in ${nativeName}`,
  overrideLabel: (localeCode: string) =>
    `Remove locale correction ${localeCode}`,
  title: (target: HilosI18nCountryNameDeleteTarget) =>
    target.kind === 'base'
      ? `Delete name · ${target.countryName} in ${target.inLanguageNativeName}`
      : `Remove correction · ${target.countryName} in ${target.localeCode}`,
  baseBody:
    'The country, languages, locales and names in other languages stay.',
  cascade: 'All locale corrections of this base name will also be deleted.',
  overrideBody:
    'Only this locale correction will be removed. The locale will inherit the current base name.',
  overrideNote:
    'The catalog supplies only base names. This correction will not return by itself.',
  current: 'Value being removed:',
  catalog:
    'If the built-in catalog knows this name, it returns immediately as an unlocked name. Otherwise, there will be no name in this language.',
  inherited: 'Base name to inherit:',
  empty: 'Empty value',
  emptyDescription: 'A saved empty string, not an absent name.',
  missing: 'The name no longer exists.',
  changed: 'The name changed. Close this window and confirm again.',
  cancel: 'Cancel',
  delete: 'Delete',
  remove: 'Remove',
  refusalTitle: "Couldn't delete the country name",
} as const

/** Bind both deletions to the tracked dispatcher, leaving all data to the subscription. */
export function createHilosI18nCountryNameDelete(
  context: HilosI18nCountryContext,
): { deleteName(target: HilosI18nCountryNameDeleteTarget): ActionHandle } {
  return {
    deleteName: (target) => {
      const payload = {
        countryId: target.countryId,
        inLanguageId: target.inLanguageId,
        nameId: target.nameId,
        expectedName: target.expectedName,
      }
      return target.kind === 'base'
        ? context.actions.dispatch(
            HILOS_I18N_COUNTRY_NAME_DELETE_ACTION,
            payload,
          )
        : context.actions.dispatch(
            HILOS_I18N_COUNTRY_NAME_OVERRIDE_DELETE_ACTION,
            {
              ...payload,
              localeId: target.localeId,
            },
          )
    },
  }
}

/**
 * Create the confirmation of a country name's deletion on the country's names
 * page: the names row is taken into the table's focus by its key and read
 * with the country card the names belong to. The name is gone when the row
 * has no base name any more, another name stands at its place (another
 * nameId) or the card is another country, and changed when its text — what
 * the window confirms and sends as `expectedName` — is not the same. The view
 * sends through `submit` with {@link createHilosI18nCountryNameDelete}.
 *
 * @param context The project's page scopes.
 * @param controller The names table holding the row live.
 * @param card The page's country card, null while there is none.
 */
export function createHilosI18nCountryNameDeleteWindow(
  context: HilosI18nCountryContext,
  controller: TableViewportController<HilosI18nNameRow>,
  card: ReadonlySignal<HilosI18nCountryCard | null>,
): HilosI18nNameDeleteWindow<HilosI18nCountryNameDeleteTarget> {
  return createHilosI18nNameDeleteWindow<
    HilosI18nCountryCard,
    HilosI18nCountryNameDeleteTarget
  >(context, controller, card, {
    sameSubject: (subject, opened) => subject.countryId === opened.countryId,
    capture: (subject, row, name) => ({
      countryId: subject.countryId,
      inLanguageId: row.inLanguageId,
      countryCode: subject.code,
      countryName: subject.summary.name || subject.code.toUpperCase(),
      inLanguageCode: row.code,
      inLanguageNativeName: row.nativeName,
      ...name,
    }),
    words: {
      missing: HILOS_I18N_COUNTRY_NAME_DELETE_COPY.missing,
      changed: HILOS_I18N_COUNTRY_NAME_DELETE_COPY.changed,
    },
  })
}
