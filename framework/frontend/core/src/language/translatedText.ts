// One word or one string in the language the server chose for the reader, and
// what the page shows of it. The records and the refusals are those of PHP
// TranslatedNoun and TranslatedString, so one record gives one answer on both
// sides (docs/agents/architecture/language-and-region.md). A page and a strings
// group read a delivered set by the same rule: whole or not at all.
import { z } from 'zod'
import {
  integerFormsFor,
  selectIntegerForm,
  type IntegerForm,
} from './integerForms.js'

interface TranslatedStringFields {
  readonly key: string
  /** Tag of the chosen translation; null when there is none. */
  readonly tag: string | null
  /** Names the caller gives values for. */
  readonly params: readonly string[]
}

/**
 * A string of a page or a group before its values are put in: a simple one with
 * one text, or a counted phrase whose `number` names the parameter that picks
 * the form. The text is null together with the tag.
 */
export type HilosTranslatedString =
  | (TranslatedStringFields & {
      readonly number: null
      readonly text: string | null
    })
  | (TranslatedStringFields & {
      readonly number: string
      readonly text: Readonly<Record<string, string>> | null
    })

/**
 * A word of the shared vocabulary: its heading and its plural forms. Without a
 * translation everything but the key is null.
 */
export interface HilosTranslatedNoun {
  readonly key: string
  readonly tag: string | null
  readonly title: string | null
  readonly forms: Readonly<Record<string, string>> | null
}

const translatedStringFields = {
  key: z.string(),
  tag: z.string().nullable(),
  params: z.array(z.string()),
}
const pluralFormsSchema = z.record(z.string(), z.string())

/** A string as the server sends it. */
export const translatedStringSchema = z.union([
  z.object({
    ...translatedStringFields,
    number: z.null(),
    text: z.string().nullable(),
  }),
  z.object({
    ...translatedStringFields,
    number: z.string(),
    text: pluralFormsSchema.nullable(),
  }),
]) satisfies z.ZodType<HilosTranslatedString>

/** A word as the server sends it. */
export const translatedNounSchema = z.object({
  key: z.string(),
  tag: z.string().nullable(),
  title: z.string().nullable(),
  forms: pluralFormsSchema.nullable(),
}) satisfies z.ZodType<HilosTranslatedNoun>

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

function indexByKey<Entry extends { readonly key: string }>(
  entries: readonly Entry[],
  isValid: (entry: Entry) => boolean,
): ReadonlyMap<string, Entry> | null {
  const index = new Map<string, Entry>()
  for (const entry of entries) {
    if (index.has(entry.key) || !isValid(entry)) {
      return null
    }
    index.set(entry.key, entry)
  }

  return index
}

/**
 * The strings of one delivered set by key, or null when the set cannot be read:
 * a key repeats, a tag is unknown, or a text or a plural form is missing.
 *
 * @param strings The strings as the server sent them.
 */
export function indexTranslatedStrings(
  strings: readonly HilosTranslatedString[],
): ReadonlyMap<string, HilosTranslatedString> | null {
  return indexByKey(strings, isValidTranslatedString)
}

/**
 * The words of one delivered set by key, or null when the set cannot be read,
 * by the rule of {@link indexTranslatedStrings}.
 *
 * @param nouns The words as the server sent them.
 */
export function indexTranslatedNouns(
  nouns: readonly HilosTranslatedNoun[],
): ReadonlyMap<string, HilosTranslatedNoun> | null {
  return indexByKey(nouns, isValidTranslatedNoun)
}

const SUBSTITUTION = /\[\[:(.*?)\]\]/gs

function refusal(key: string, reason: string): TypeError {
  return new TypeError(`${key}: ${reason}`)
}

function listed(names: readonly string[]): string {
  return names.map((name) => JSON.stringify(name)).join(', ')
}

function requireDeclaredNames(
  { key, params }: HilosTranslatedString,
  values: Readonly<Record<string, string>>,
): void {
  const missing = params.filter((name) => !Object.hasOwn(values, name))
  const undeclared = Object.keys(values).filter(
    (name) => !params.includes(name),
  )
  const reasons: string[] = []
  if (missing.length > 0) {
    reasons.push(`no value for ${listed(missing)}`)
  }
  if (undeclared.length > 0) {
    reasons.push(`a value for the undeclared ${listed(undeclared)}`)
  }
  if (reasons.length > 0) {
    throw refusal(key, `${reasons.join('; ')}.`)
  }
}

// One pass with a function: a value that reads like a substitution or like a
// replacement pattern such as `$&` stays as it is.
function fill(text: string, values: Readonly<Record<string, string>>): string {
  return text.replace(SUBSTITUTION, (written, name: string) =>
    Object.hasOwn(values, name) ? values[name] : written,
  )
}

/**
 * Put the values into a string, or answer its key when there is no translation.
 * The values are judged first and the count after them, even without a
 * translation. The count only picks the form; what stands in its place is the
 * value under its name.
 *
 * @param string The string as the server sent it.
 * @param values Ready texts by declared name, already in the reader's formats.
 * @param count The count of a counted phrase; left out for a simple string.
 * @returns Plain text, to be shown as text.
 * @throws TypeError If the names differ from the declared ones, a counted phrase
 *   has no count or a simple string has one.
 * @throws RangeError If the translation is there and the count is not a safe integer.
 */
export function renderTranslatedString(
  string: HilosTranslatedString,
  values: Readonly<Record<string, string>> = {},
  count?: number,
): string {
  requireDeclaredNames(string, values)
  const { key, tag } = string
  if (string.number === null) {
    if (count !== undefined) {
      throw refusal(key, 'a simple string takes no count.')
    }

    return tag === null ? key : fill(string.text!, values)
  }
  if (count === undefined) {
    throw refusal(key, 'a counted phrase needs a count.')
  }

  return tag === null
    ? key
    : fill(string.text![selectIntegerForm(tag, count)], values)
}

/** Word in a heading or before a count; its key when there is no translation. */
export function translatedNounHeading(noun: HilosTranslatedNoun): string {
  return noun.title ?? noun.key
}

/** Word for one item shown without a count: the form for 1, not always the one named "one". */
export function translatedNounSingle(noun: HilosTranslatedNoun): string {
  return translatedNounForCount(noun, 1)
}

/**
 * Word right after a count, in the form of that count; its key when there is no
 * translation.
 *
 * @param noun The word as the server sent it.
 * @param count The count the word stands after.
 * @throws RangeError If the translation is there and the count is not a safe integer.
 */
export function translatedNounForCount(
  noun: HilosTranslatedNoun,
  count: number,
): string {
  return noun.tag === null
    ? noun.key
    : noun.forms![selectIntegerForm(noun.tag, count)]
}
