import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  hilosTableRowEditSource,
  type HilosRowEditSource,
} from '../../conflict/rowEditSession.js'
import { type ActionHandle } from '../../connection/actionLifecycle.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import { hilosI18nDeletePage } from './hilosI18nDeleteWindow.js'
import {
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
} from './hilosI18nLanguage.js'
import { type HilosI18nLocaleRow } from './hilosI18nLocales.js'
import { hilosI18nLocaleCountryLabel } from './hilosI18nLocaleWindow.js'

/** Tracked deletion door on the language's locales page. */
export const HILOS_I18N_LOCALE_DELETE_ACTION = 'hilos_i18n_locale_delete'

/** The identity and labels frozen when a locale's confirmation opens. */
export interface HilosI18nLocaleDeleteTarget {
  readonly languageId: number
  readonly countryId: number | null
  readonly localeId: number
  readonly languageCode: string
  readonly countryCode: string | null
  readonly localeCode: string
  readonly nativeName: string
  readonly countryLabel: string | null
}

/** Shared confirmation copy; the server alone decides whether deletion is allowed. */
export const HILOS_I18N_LOCALE_DELETE_COPY = {
  title: (nativeName: string, countryLabel: string | null) =>
    countryLabel === null
      ? `Delete locale · ${nativeName} without a country`
      : `Delete locale · ${nativeName} in ${countryLabel}`,
  body: (languageCode: string, countryCode: string | null) =>
    countryCode === null
      ? `This removes the base formats of ${languageCode}. The language will have no formats of its own without a country and will fall back to the default language.`
      : `This removes the formats of this pair. Text in this language and country will use the language's countryless locale — ${languageCode}.`,
  note: 'Switch the locale off before deleting it. If a country uses it as its default, choose another locale for that country first. Remove any language or country name overrides for this locale first; deletion never removes them.',
  cancel: 'Cancel',
  confirm: 'Delete',
  refusalTitle: "Couldn't delete the locale",
  elsewhere: 'Deleted elsewhere.',
  changed: 'This locale changed. Close this window and confirm again.',
} as const

/** Dispatch the captured locale and parent IDs, preserving the countryless null. */
export function createHilosI18nLocaleDelete(
  context: HilosI18nLanguageContext,
): {
  deleteLocale(
    languageId: number,
    countryId: number | null,
    localeId: number,
  ): ActionHandle
} {
  return {
    deleteLocale: (languageId, countryId, localeId) =>
      context.actions.dispatch(HILOS_I18N_LOCALE_DELETE_ACTION, {
        languageId,
        countryId,
        localeId,
      }),
  }
}

/**
 * The locale a delete window reads: the pair's row of the locales table with
 * the language card it belongs to, or null when the pair has no locale or the
 * card is another language.
 *
 * @param card The language card, null while there is none.
 * @param row The locales table's row.
 */
function hilosI18nLocaleDeleteFrom(
  card: HilosI18nLanguageCard | null,
  row: HilosI18nLocaleRow | null | undefined,
): HilosI18nLocaleDeleteTarget | null {
  if (
    card === null ||
    row == null ||
    row.localeId === null ||
    row.localeCode === null ||
    row.formats === null ||
    row.languageId !== card.languageId
  ) {
    return null
  }

  return {
    languageId: row.languageId,
    countryId: row.countryId,
    localeId: row.localeId,
    languageCode: card.code,
    countryCode: row.countryCode,
    localeCode: row.localeCode,
    nativeName: card.nativeName,
    countryLabel: hilosI18nLocaleCountryLabel(row),
  }
}

/**
 * Create the confirmation of a locale's deletion on the language's locales
 * page: the locale is taken into the locales table's focus by its row key and
 * read with the language card, which the body names it by. The locale is gone
 * when the pair has no locale any more, another locale stands at its place or
 * the card is another language, and changed when a label the body names — the
 * language's native name, the country's label — is not the same. The view
 * sends through `submit` with {@link createHilosI18nLocaleDelete}.
 *
 * @param context The project's page scopes.
 * @param controller The locales table holding the row live.
 * @param card The page's language card, null while there is none.
 */
export function createHilosI18nLocaleDeleteWindow(
  context: HilosI18nLanguageContext,
  controller: TableViewportController<HilosI18nLocaleRow>,
  card: ReadonlySignal<HilosI18nLanguageCard | null>,
): HilosRowDelete<HilosI18nLocaleDeleteTarget> {
  const focus = hilosTableRowEditSource(controller, (row) => row.rowKey)
  const source: HilosRowEditSource<HilosI18nLocaleDeleteTarget> = {
    open(key) {
      const subject = card.get()
      if (subject === null) return null
      const row = focus.open(key)
      if (row === null) return null
      const fresh = hilosI18nLocaleDeleteFrom(subject, row)
      if (fresh === null) focus.close()

      return fresh
    },
    live: computedSignal(
      () =>
        hilosI18nLocaleDeleteFrom(card.get(), focus.live.get()) ?? undefined,
    ),
    close: () => focus.close(),
  }

  return createHilosRowDelete<
    HilosI18nLocaleDeleteTarget,
    HilosI18nLocaleDeleteTarget
  >({
    source,
    capture: (fresh) => ({ ...fresh }),
    sameTarget: (opened, live) =>
      live.languageId === opened.languageId &&
      live.countryId === opened.countryId &&
      live.localeId === opened.localeId,
    unchanged: (opened, live) =>
      live.nativeName === opened.nativeName &&
      live.countryLabel === opened.countryLabel,
    page: hilosI18nDeletePage(context),
    words: {
      deleted: HILOS_I18N_LOCALE_DELETE_COPY.elsewhere,
      changed: HILOS_I18N_LOCALE_DELETE_COPY.changed,
    },
  })
}
