import {
  hilosAvailableLanguages,
  type HilosAvailableLanguage,
  type HilosAvailableLocale,
} from './availableLanguages.js'
import { hilosBrowserLanguages } from './browserLanguages.js'
import { countryFlag } from './countryFlag.js'
import type { HilosLanguageChoice } from './languageChoiceState.js'
import { hilosTabLanguage, type HilosTabLanguage } from './tabLanguageState.js'
import { computedSignal, type ReadonlySignal } from '../state/signal.js'

/** Copy of the header language menu. */
export const LANGUAGE_MENU_COPY = {
  menu: 'Language',
  allLanguages: 'All languages…',
} as const

/**
 * Format the accessible label for the header language menu button.
 *
 * @param name The current language's display name.
 */
export function formatHilosLanguageLabel(name: string): string {
  return `Language: ${name}`
}

export interface HilosLanguageSuggestion {
  readonly language: HilosAvailableLanguage
  readonly locale: HilosAvailableLocale | null
}

export interface HilosLanguageMenuRow {
  readonly languageCode: string
  readonly name: string
  readonly countryName: string | null
  readonly flag: string
  readonly checked: boolean
  readonly accessibleName: string
  /**
   * What pressing the row chooses: a row with a country chooses its
   * language and that variant; a row without one chooses the language alone,
   * its region fitted by the server.
   */
  readonly choice: HilosLanguageChoice
}

export interface HilosLanguageMenu {
  readonly label: string
  readonly current: HilosLanguageMenuRow
  readonly suggestions: readonly HilosLanguageMenuRow[]
}

const LANGUAGE_SUBTAG_PATTERN = /^[a-zA-Z]{2,3}$/
const REGION_SUBTAG_PATTERN = /^[a-zA-Z]{2}$/
const SCRIPT_SUBTAG_PATTERN = /^[a-zA-Z]{4}$/

interface ParsedTag {
  readonly languageCode: string
  readonly regionCode: string | null
}

function parseBrowserLanguageTag(rawTag: string): ParsedTag | null {
  const subtags = rawTag.trim().split(/[-_]/)
  if (!LANGUAGE_SUBTAG_PATTERN.test(subtags[0])) {
    return null
  }
  const languageCode = subtags[0].toLowerCase()

  const candidateIndex =
    subtags.length > 1 && SCRIPT_SUBTAG_PATTERN.test(subtags[1]) ? 2 : 1

  const regionCode =
    subtags.length > candidateIndex &&
    REGION_SUBTAG_PATTERN.test(subtags[candidateIndex])
      ? subtags[candidateIndex].toLowerCase()
      : null

  return { languageCode, regionCode }
}

/**
 * Suggest available languages based on browser language tags.
 *
 * Traverses tags in order, emitting at most one suggestion per language.
 * The first tag matching an available language wins. A matching locale variant
 * is selected when its lower-case country code equals the tag's region code;
 * otherwise the locale is null. Does not exclude the current tab language.
 *
 * @param tags Browser language tags (e.g. from `readBrowserLanguages()`).
 * @param languages Languages currently available to the application.
 * @returns Ordered list of suggested languages and their optional locales.
 */
export function suggestBrowserLanguages(
  tags: readonly string[],
  languages: readonly HilosAvailableLanguage[],
): readonly HilosLanguageSuggestion[] {
  const suggestions: HilosLanguageSuggestion[] = []
  const seenLanguageIds = new Set<number>()

  for (const tag of tags) {
    const parsed = parseBrowserLanguageTag(tag)
    if (parsed === null) {
      continue
    }

    const language = languages.find((lang) => lang.code === parsed.languageCode)
    if (language === undefined) {
      continue
    }

    if (seenLanguageIds.has(language.id)) {
      continue
    }
    seenLanguageIds.add(language.id)

    const locale =
      parsed.regionCode !== null
        ? (language.locales.find(
            (loc) => loc.countryCode?.toLowerCase() === parsed.regionCode,
          ) ?? null)
        : null

    suggestions.push({ language, locale })
  }

  return suggestions
}

/**
 * The text, flag, and choice of a language with its optional country.
 *
 * @param language The row's language.
 * @param locale The row's region, or null when it has none.
 * @param checked Whether this is the menu's current row.
 */
export function resolveLanguageRow(
  language: Pick<HilosAvailableLanguage, 'id' | 'code' | 'nativeName'>,
  locale: HilosAvailableLocale | null,
  checked: boolean,
): HilosLanguageMenuRow {
  const countryCode = locale?.countryCode ?? null
  const countryName =
    countryCode === null ? null : (locale?.countryName ?? null)

  return {
    languageCode: language.code,
    name: language.nativeName,
    countryName,
    flag: countryFlag(countryCode),
    checked,
    accessibleName:
      countryName === null
        ? language.nativeName
        : `${language.nativeName}, ${countryName}`,
    choice: {
      languageId: language.id,
      localeId: countryCode === null ? null : (locale?.id ?? null),
    },
  }
}

/**
 * Resolve the state of the language menu for the current tab.
 *
 * @param tab The tab's active language and region, or null when not yet resolved.
 * @param languages Available languages from the server, or null before loaded.
 * @param tags Browser language tags requested by the client.
 * @returns The resolved menu view-model, or null when tab language is null.
 */
export function resolveLanguageMenu(
  tab: HilosTabLanguage | null,
  languages: readonly HilosAvailableLanguage[] | null,
  tags: readonly string[],
): HilosLanguageMenu | null {
  if (tab === null) {
    return null
  }

  const currentLang = languages?.find((lang) => lang.id === tab.languageId)
  const currentLocale =
    currentLang?.locales.find((loc) => loc.id === tab.localeId) ?? null
  const current = resolveLanguageRow(
    {
      id: tab.languageId,
      code: tab.languageCode,
      nativeName: currentLang?.nativeName ?? tab.languageCode,
    },
    currentLocale,
    true,
  )

  const rawSuggestions =
    languages !== null ? suggestBrowserLanguages(tags, languages) : []

  const suggestions: HilosLanguageMenuRow[] = rawSuggestions
    .filter((item) => item.language.id !== tab.languageId)
    .map(({ language, locale }) => resolveLanguageRow(language, locale, false))

  return {
    label: formatHilosLanguageLabel(current.name),
    current,
    suggestions,
  }
}

/**
 * The language menu view-model for the current tab, or null before tab language resolves.
 */
export const hilosLanguageMenu: ReadonlySignal<HilosLanguageMenu | null> =
  computedSignal(() =>
    resolveLanguageMenu(
      hilosTabLanguage.get(),
      hilosAvailableLanguages.languages.get(),
      hilosBrowserLanguages.get(),
    ),
  )
