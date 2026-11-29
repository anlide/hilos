import {
  hilosAvailableLanguages,
  type HilosAvailableLanguage,
} from './availableLanguages.js'
import { hilosBrowserLanguages } from './browserLanguages.js'
import { countryFlag } from './countryFlag.js'
import { hilosLanguageAddresses } from './languageAddresses.js'
import {
  hilosLanguageChoice,
  type HilosLanguageChoice,
} from './languageChoiceState.js'
import { suggestBrowserLanguages } from './languageMenu.js'
import { hilosTabLanguage, type HilosTabLanguage } from './tabLanguageState.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../state/signal.js'

/** The position the language window stands in: the short list, or every language with its regions. */
export type HilosLanguageWindowView = 'simple' | 'full'

/** Copy of the tab's language window, in English until the interface is translated. */
export const LANGUAGE_WINDOW_COPY = {
  simpleTitle: 'Language',
  fullTitle: 'Language and region',
  suggested: 'Suggested by your browser',
  allLanguages: 'All languages',
  toFull: 'Language and region…',
  toSimple: 'Simpler',
  close: 'Close',
  noRegion: 'No region',
  noRegions: 'No regions',
  defaultRegion: 'selected, default region',
  loading: 'Loading languages',
} as const

/** The language and the region the window marks; a null region marks the language alone. */
export interface HilosLanguageWindowMark {
  readonly languageId: number
  readonly localeId: number | null
}

/** One browser suggestion at the top of the window. */
export interface HilosLanguageWindowSuggestion {
  readonly languageId: number
  readonly languageCode: string
  readonly name: string
  readonly localeId: number | null
  readonly countryName: string | null
  readonly flag: string
  readonly marked: boolean
  /** What pressing the suggestion chooses: its language and its variant, if any. */
  readonly choice: HilosLanguageChoice
}

/** One region of a language; the country name is null for a locale without a country. */
export interface HilosLanguageWindowVariant {
  readonly localeId: number
  readonly localeCode: string
  readonly countryName: string | null
  readonly flag: string
  readonly pressed: boolean
  /** What pressing the variant chooses: its language and this region, "No region" too. */
  readonly choice: HilosLanguageChoice
}

/** One available language with its regions, in the order of the list. */
export interface HilosLanguageWindowLanguage {
  readonly languageId: number
  readonly languageCode: string
  readonly name: string
  readonly marked: boolean
  readonly markedCountryName: string | null
  readonly markedWithoutRegion: boolean
  readonly variants: readonly HilosLanguageWindowVariant[]
  /** What pressing the language in the simple view chooses: the language alone. */
  readonly choice: HilosLanguageChoice
}

/** What the window shows: the browser's suggestions and every available language. */
export interface HilosLanguageWindowContent {
  readonly suggestions: readonly HilosLanguageWindowSuggestion[]
  readonly languages: readonly HilosLanguageWindowLanguage[]
}

const windowView = createSignal<HilosLanguageWindowView | null>(null)

/**
 * The view the tab's one language window stands in, or null while it is
 * closed. The read side of the window's state, exported on its own so the
 * application shell, which mounts the window, reads it apart from the surfaces
 * that open it.
 */
export const hilosLanguageWindowView: ReadonlySignal<HilosLanguageWindowView | null> =
  windowView

/**
 * Open the window in its simple view - from any surface, the header menu's
 * "All languages…" among them. An open window returns to the simple view: the
 * view is a position of the window, and the last one is not remembered.
 */
export function openLanguageWindow(): void {
  windowView.set('simple')
}

/**
 * Move the open window to a view - "Language and region…" and "Simpler". A
 * closed window stays closed.
 *
 * @param view The view to stand in.
 */
export function showLanguageWindowView(view: HilosLanguageWindowView): void {
  if (windowView.get() === null) return
  windowView.set(view)
}

/** Close the window - Esc, the cross, "Close"; the view goes with it. */
export function closeLanguageWindow(): void {
  windowView.set(null)
}

/**
 * The mark the window shows: the person's choice (mockup CUR).
 *
 * A chosen language in the list is marked, with its chosen region when that
 * region is among the language's variants and alone otherwise. A choice that is
 * not available now has already been replaced by the default the tab speaks,
 * so the mark shows what is in effect: the tab's language, with no region — as
 * when nothing was chosen. The region the tab was fitted to is never marked.
 *
 * @param choice The person's choice, or null when nothing was chosen.
 * @param tab The tab's active language and region, or null when it has none.
 * @param languages Available languages from the server, or null before loaded.
 * @returns The mark, or null when no available language is chosen and the tab
 *   has no language.
 */
export function languageWindowMark(
  choice: HilosLanguageChoice | null,
  tab: HilosTabLanguage | null,
  languages: readonly HilosAvailableLanguage[] | null,
): HilosLanguageWindowMark | null {
  const chosen =
    choice === null
      ? undefined
      : languages?.find((language) => language.id === choice.languageId)
  if (choice !== null && chosen !== undefined) {
    const regionAvailable = chosen.locales.some(
      (locale) => locale.id === choice.localeId,
    )

    return {
      languageId: chosen.id,
      localeId: regionAvailable ? choice.localeId : null,
    }
  }
  if (tab === null) {
    return null
  }

  return { languageId: tab.languageId, localeId: null }
}

/**
 * The flag of a country code, or an empty string for a locale without one.
 *
 * @param countryCode The locale's country code, if any.
 */
function flagOf(countryCode: string | null | undefined): string {
  return countryCode !== null && countryCode !== undefined
    ? countryFlag(countryCode)
    : ''
}

/**
 * One language of the list with its regions and what of it is marked.
 *
 * @param mark The marked language and region, or null when nothing is marked.
 * @param language The available language.
 */
function resolveWindowLanguage(
  mark: HilosLanguageWindowMark | null,
  language: HilosAvailableLanguage,
): HilosLanguageWindowLanguage {
  const marked = mark !== null && mark.languageId === language.id
  const markedLocaleId = marked ? mark.localeId : null

  const variants: HilosLanguageWindowVariant[] = language.locales.map(
    (locale) => ({
      localeId: locale.id,
      localeCode: locale.code,
      countryName: locale.countryCode === null ? null : locale.countryName,
      flag: flagOf(locale.countryCode),
      pressed: markedLocaleId !== null && markedLocaleId === locale.id,
      choice: { languageId: language.id, localeId: locale.id },
    }),
  )

  return {
    languageId: language.id,
    languageCode: language.code,
    name: language.nativeName,
    marked,
    markedCountryName:
      variants.find((variant) => variant.pressed)?.countryName ?? null,
    markedWithoutRegion: marked && markedLocaleId === null,
    variants,
    choice: { languageId: language.id, localeId: null },
  }
}

/**
 * Resolve what the language window shows.
 *
 * The suggestions keep the current language, unlike the menu's. A suggestion
 * is marked only when the mark is exactly its variant; the languages keep the
 * order of the list. A mark on a language outside the list marks nothing.
 *
 * @param mark The marked language and region, or null when nothing is marked.
 * @param languages Available languages from the server, or null before loaded.
 * @param tags Browser language tags requested by the client.
 * @returns The window's content, or null while the languages are not loaded.
 */
export function resolveLanguageWindow(
  mark: HilosLanguageWindowMark | null,
  languages: readonly HilosAvailableLanguage[] | null,
  tags: readonly string[],
): HilosLanguageWindowContent | null {
  if (languages === null) {
    return null
  }

  const suggestions: HilosLanguageWindowSuggestion[] = suggestBrowserLanguages(
    tags,
    languages,
  ).map(({ language, locale }) => {
    const localeId = locale?.id ?? null

    return {
      languageId: language.id,
      languageCode: language.code,
      name: language.nativeName,
      localeId,
      countryName: locale?.countryName ?? null,
      flag: flagOf(locale?.countryCode),
      marked:
        mark !== null &&
        mark.languageId === language.id &&
        mark.localeId === localeId,
      choice: { languageId: language.id, localeId },
    }
  })

  return {
    suggestions,
    languages: languages.map((language) =>
      resolveWindowLanguage(mark, language),
    ),
  }
}

/**
 * The language window's content for the current tab, or null before the list
 * of languages arrives. On a tab whose language its address names, a choice of
 * another language does not take effect and is not marked: the address's
 * language is marked, with no region, as when nothing was chosen.
 */
export const hilosLanguageWindowContent: ReadonlySignal<HilosLanguageWindowContent | null> =
  computedSignal(() => {
    const languages = hilosAvailableLanguages.languages.get()
    const tab = hilosTabLanguage.get()
    const choice = hilosLanguageChoice.get()
    const overruled =
      hilosLanguageAddresses.get() !== null &&
      choice?.languageId !== tab?.languageId

    return resolveLanguageWindow(
      languageWindowMark(overruled ? null : choice, tab, languages),
      languages,
      hilosBrowserLanguages.get(),
    )
  })
