import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import {
  renderTranslatedString,
  translatedNounForCount,
  translatedNounHeading,
  translatedNounSchema,
  translatedNounSingle,
  translatedStringSchema,
} from '../../src/language/translatedText.js'

interface NounExample {
  case: string
  sent: unknown
  shown: {
    heading: string
    single: string
    counts: [count: number, text: string][]
  }
}

interface GivenValues {
  values: Record<string, string>
  count: number | null
}

interface StringExample {
  case: string
  sent: unknown
  shown: (GivenValues & { text: string })[]
  refused: (GivenValues & { words: string })[]
}

// The declarations above each record in the file belong to the server's half.
const examples = JSON.parse(
  readFileSync(
    new URL(
      '../../../../tests/Fixtures/I18n/translated-texts.json',
      import.meta.url,
    ),
    'utf8',
  ),
) as { nouns: NounExample[]; strings: StringExample[] }

describe('translated text', () => {
  it('shows the words and the strings of the shared examples', () => {
    for (const { case: name, sent, shown } of examples.nouns) {
      const noun = translatedNounSchema.parse(sent)
      expect(noun, name).toEqual(sent)
      expect(translatedNounHeading(noun), name).toBe(shown.heading)
      expect(translatedNounSingle(noun), name).toBe(shown.single)
      for (const [count, text] of shown.counts) {
        expect(translatedNounForCount(noun, count), `${name}, ${count}`).toBe(
          text,
        )
      }
    }
    for (const { case: name, sent, shown } of examples.strings) {
      const string = translatedStringSchema.parse(sent)
      expect(string, name).toEqual(sent)
      for (const { values, count, text } of shown) {
        expect(
          renderTranslatedString(string, values, count ?? undefined),
          name,
        ).toBe(text)
      }
    }

    const written = translatedStringSchema.parse({
      key: 'welcome',
      tag: 'en',
      params: ['name'],
      number: null,
      text: 'Hello, [[:name]] of [[:constructor]]',
    })
    expect(renderTranslatedString(written, { name: 'Ada' })).toBe(
      'Hello, Ada of [[:constructor]]',
    )
  })

  it('refuses mistaken values in the words of the server', () => {
    for (const { case: name, sent, refused } of examples.strings) {
      const string = translatedStringSchema.parse(sent)
      for (const { values, count, words } of refused) {
        expect(
          () => renderTranslatedString(string, values, count ?? undefined),
          name,
        ).toThrow(new TypeError(words))
      }
    }

    const built = translatedStringSchema.parse({
      key: 'built_by',
      tag: 'en',
      params: ['constructor'],
      number: null,
      text: 'Built by [[:constructor]]',
    })
    expect(() => renderTranslatedString(built)).toThrow(
      new TypeError('built_by: no value for "constructor".'),
    )

    const phrase = {
      key: 'unread_total',
      params: ['count'],
      number: 'count',
    }
    const translated = translatedStringSchema.parse({
      ...phrase,
      tag: 'en',
      text: { one: '[[:count]] message', other: '[[:count]] messages' },
    })
    const missing = translatedStringSchema.parse({
      ...phrase,
      tag: null,
      text: null,
    })
    expect(() =>
      renderTranslatedString(translated, { count: '1.5' }, 1.5),
    ).toThrow(RangeError)
    expect(renderTranslatedString(missing, { count: '1.5' }, 1.5)).toBe(
      'unread_total',
    )
  })

  it('rejects a record without a field or with a field of another type', () => {
    const noun = { key: 'session', tag: null, title: null, forms: null }
    const phrase = {
      key: 'unread_total',
      tag: null,
      params: ['count'],
      number: 'count',
      text: null,
    }
    for (const [schema, record] of [
      [translatedNounSchema, noun],
      [translatedStringSchema, phrase],
    ] as const) {
      expect(schema.safeParse(record).success, record.key).toBe(true)
      for (const field of Object.keys(record)) {
        const rest = Object.fromEntries(
          Object.entries(record).filter(([name]) => name !== field),
        )
        expect(schema.safeParse(rest).success, `no ${field}`).toBe(false)
        expect(
          schema.safeParse({ ...rest, [field]: 5 }).success,
          `${field} is a number`,
        ).toBe(false)
      }
    }

    expect(
      translatedNounSchema.safeParse({ ...noun, forms: { one: 1 } }).success,
    ).toBe(false)
    const forms = { one: '1 message' }
    expect(
      translatedStringSchema.safeParse({ ...phrase, text: forms }).success,
    ).toBe(true)
    for (const changed of [
      { params: { count: 'count' } },
      { text: '5 messages' },
      { text: { one: null } },
      { number: null, text: forms },
    ]) {
      expect(
        translatedStringSchema.safeParse({ ...phrase, ...changed }).success,
        JSON.stringify(changed),
      ).toBe(false)
    }
  })
})
