// One word or one string in the language the server chose for the reader, and
// what the page shows of it. The records and the refusals are those of PHP
// TranslatedNoun and TranslatedString, so one record gives one answer on both
// sides (docs/agents/architecture/language-and-region.md).
//
// SCAFFOLD: no browser caller yet; the tab receives the records and shows them
// first in HIL-2997.
import { z } from 'zod'
import { selectIntegerForm } from './integerForms.js'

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
