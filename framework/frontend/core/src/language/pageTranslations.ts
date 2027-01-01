// Read-only access to the translations delivered for the currently open page.
// The single source is the current page scope's `pageTranslations` data slot:
// one reactive index is parsed lazily on each change and dropped when the page
// scope changes or an unreadable replacement arrives.
//
// SCAFFOLD: no screen caller yet; pages begin reading translations through
// this entry in HIL-3001.

import { z } from 'zod'
import { type ScopeManager } from '../state/ScopeManager.js'
import { computedSignal } from '../state/signal.js'
import { integerFormsFor, type IntegerForm } from './integerForms.js'
import {
  renderTranslatedString,
  translatedNounForCount,
  translatedNounHeading,
  translatedNounSchema,
  translatedNounSingle,
  translatedStringSchema,
  type HilosTranslatedNoun,
  type HilosTranslatedString,
} from './translatedText.js'

/** Wire key of the current page's delivered translation bundle. */
const PAGE_TRANSLATIONS_KEY = 'pageTranslations'

const pageTranslationsPayloadSchema = z.object({
  strings: z.array(translatedStringSchema),
  nouns: z.array(translatedNounSchema),
})

/**
 * Read-only access to the strings and nouns delivered for the currently open
 * page. Every method reads the latest valid page translation bundle and returns
 * `undefined` when no valid bundle or matching declaration is present.
 */
export interface HilosPageTranslations {
  /**
   * Render a declared page string, or `undefined` when the current page has no
   * valid translation bundle or no string under `key`.
   *
   * @param key Declared string key of the current page.
   * @param values Ready texts by declared parameter name, already formatted.
   * @param count Integer count for a counted phrase; omit for a simple string.
   * @throws TypeError If the supplied names or count presence disagree with the
   *   declaration.
   * @throws RangeError If a translated counted phrase receives a count that is
   *   not a safe integer.
   */
  string(
    key: string,
    values?: Readonly<Record<string, string>>,
    count?: number,
  ): string | undefined

  /**
   * Word in a heading or before a count, or `undefined` when the current page
   * has no valid translation bundle or no noun under `key`.
   *
   * @param key Declared noun key of the current page.
   */
  nounHeading(key: string): string | undefined

  /**
   * Word for one item shown without a count (the form for 1), or `undefined`
   * when the current page has no valid translation bundle or no noun under
   * `key`.
   *
   * @param key Declared noun key of the current page.
   */
  nounSingle(key: string): string | undefined

  /**
   * Word right after a count in the form of that count, or `undefined` when the
   * current page has no valid translation bundle or no noun under `key`.
   *
   * @param key Declared noun key of the current page.
   * @param count Integer count that picks the plural form.
   * @throws RangeError If a translated noun receives a count that is not a
   *   safe integer.
   */
  nounForCount(key: string, count: number): string | undefined
}

interface PageTranslationsIndex {
  readonly strings: ReadonlyMap<string, HilosTranslatedString>
  readonly nouns: ReadonlyMap<string, HilosTranslatedNoun>
}

const EMPTY_INDEX: PageTranslationsIndex = Object.freeze({
  strings: new Map<string, HilosTranslatedString>(),
  nouns: new Map<string, HilosTranslatedNoun>(),
})

function requiredFormsFor(tag: string): readonly IntegerForm[] | null {
  try {
    return integerFormsFor(tag)
  } catch {
    return null
  }
}

function hasAllForms(
  forms: Readonly<Record<string, string>>,
  required: readonly IntegerForm[],
): boolean {
  return required.every((form) => Object.hasOwn(forms, form))
}

function isValidTranslatedString(entry: HilosTranslatedString): boolean {
  if (entry.tag === null) {
    return entry.text === null
  }
  const required = requiredFormsFor(entry.tag)
  if (required === null || entry.text === null) {
    return false
  }
  if (entry.number === null) {
    return true
  }

  return hasAllForms(entry.text, required)
}

function isValidTranslatedNoun(entry: HilosTranslatedNoun): boolean {
  if (entry.tag === null) {
    return entry.title === null && entry.forms === null
  }
  const required = requiredFormsFor(entry.tag)
  if (required === null || entry.title === null || entry.forms === null) {
    return false
  }

  return hasAllForms(entry.forms, required)
}

function parsePageTranslations(raw: unknown): PageTranslationsIndex {
  const parsed = pageTranslationsPayloadSchema.safeParse(raw)
  if (!parsed.success) {
    return EMPTY_INDEX
  }

  const strings = new Map<string, HilosTranslatedString>()
  for (const entry of parsed.data.strings) {
    if (strings.has(entry.key) || !isValidTranslatedString(entry)) {
      return EMPTY_INDEX
    }
    strings.set(entry.key, entry)
  }

  const nouns = new Map<string, HilosTranslatedNoun>()
  for (const entry of parsed.data.nouns) {
    if (nouns.has(entry.key) || !isValidTranslatedNoun(entry)) {
      return EMPTY_INDEX
    }
    nouns.set(entry.key, entry)
  }

  return { strings, nouns }
}

/**
 * Create a read-only handle to the translation bundle of the currently open
 * page. Create it once for a screen and call its methods inside a reactive
 * derivation such as `computedSignal(() => texts.string('key') ?? fallback)`:
 * each call tracks the current page scope's `pageTranslations` slot and parses
 * the bundle once per change.
 *
 * @param scopes The application's scope-partitioned stores.
 */
export function pageTranslations(scopes: ScopeManager): HilosPageTranslations {
  const raw = scopes.pageDataSignal(PAGE_TRANSLATIONS_KEY)
  const index = computedSignal<PageTranslationsIndex>(() =>
    parsePageTranslations(raw.get()),
  )

  return Object.freeze({
    string(
      key: string,
      values?: Readonly<Record<string, string>>,
      count?: number,
    ): string | undefined {
      const entry = index.get().strings.get(key)
      if (entry === undefined) {
        return undefined
      }

      return renderTranslatedString(entry, values, count)
    },
    nounHeading(key: string): string | undefined {
      const entry = index.get().nouns.get(key)
      if (entry === undefined) {
        return undefined
      }

      return translatedNounHeading(entry)
    },
    nounSingle(key: string): string | undefined {
      const entry = index.get().nouns.get(key)
      if (entry === undefined) {
        return undefined
      }

      return translatedNounSingle(entry)
    },
    nounForCount(key: string, count: number): string | undefined {
      const entry = index.get().nouns.get(key)
      if (entry === undefined) {
        return undefined
      }

      return translatedNounForCount(entry, count)
    },
  })
}
