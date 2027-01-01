import { describe, expect, it } from 'vitest'
import { pageTranslations } from '../../src/language/pageTranslations.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { computedSignal, subscribeSignal } from '../../src/state/signal.js'

const PAGE_TRANSLATIONS_SLOT = 'pageTranslations'

describe('pageTranslations', () => {
  it('returns undefined before an answer, on empty or one-kind lists, and for unknown keys, while returning keys without translations', () => {
    const scopes = new ScopeManager()
    const texts = pageTranslations(scopes)

    expect(texts.string('search_placeholder')).toBeUndefined()
    expect(texts.nounHeading('session')).toBeUndefined()
    expect(texts.nounSingle('session')).toBeUndefined()
    expect(texts.nounForCount('session', 2)).toBeUndefined()

    const page = scopes.openPage('overview')
    expect(texts.string('search_placeholder')).toBeUndefined()
    expect(texts.nounHeading('session')).toBeUndefined()

    page.data.set(PAGE_TRANSLATIONS_SLOT, null)
    expect(texts.string('search_placeholder')).toBeUndefined()
    expect(texts.nounHeading('session')).toBeUndefined()

    page.data.set(PAGE_TRANSLATIONS_SLOT, { strings: [], nouns: [] })
    expect(texts.string('search_placeholder')).toBeUndefined()
    expect(texts.nounHeading('session')).toBeUndefined()
    expect(texts.nounSingle('session')).toBeUndefined()
    expect(texts.nounForCount('session', 1)).toBeUndefined()

    page.data.set(PAGE_TRANSLATIONS_SLOT, {
      strings: [
        {
          key: 'search_placeholder',
          tag: 'en',
          params: [],
          number: null,
          text: 'Search',
        },
        {
          key: 'untranslated_copy',
          tag: null,
          params: [],
          number: null,
          text: null,
        },
      ],
      nouns: [],
    })
    expect(texts.string('search_placeholder')).toBe('Search')
    expect(texts.string('untranslated_copy')).toBe('untranslated_copy')
    expect(texts.string('unknown_key')).toBeUndefined()
    expect(texts.nounHeading('session')).toBeUndefined()

    page.data.set(PAGE_TRANSLATIONS_SLOT, {
      strings: [],
      nouns: [
        {
          key: 'session',
          tag: 'en',
          title: 'Sessions',
          forms: { one: 'session', other: 'sessions' },
        },
        {
          key: 'untranslated_noun',
          tag: null,
          title: null,
          forms: null,
        },
      ],
    })
    expect(texts.string('search_placeholder')).toBeUndefined()
    expect(texts.nounHeading('session')).toBe('Sessions')
    expect(texts.nounSingle('session')).toBe('session')
    expect(texts.nounForCount('session', 2)).toBe('sessions')
    expect(texts.nounHeading('untranslated_noun')).toBe('untranslated_noun')
    expect(texts.nounSingle('untranslated_noun')).toBe('untranslated_noun')
    expect(texts.nounForCount('untranslated_noun', 5)).toBe('untranslated_noun')
    expect(texts.nounHeading('unknown_noun')).toBeUndefined()

    scopes.dropPage()
    expect(texts.nounHeading('session')).toBeUndefined()
    expect(texts.nounSingle('session')).toBeUndefined()
    expect(texts.nounForCount('session', 1)).toBeUndefined()
  })

  it('keeps same-key strings and nouns separate and selects forms by each record tag', () => {
    const scopes = new ScopeManager()
    const texts = pageTranslations(scopes)
    const page = scopes.openPage('mixed_tags')

    page.data.set(PAGE_TRANSLATIONS_SLOT, {
      strings: [
        {
          key: 'session',
          tag: 'en',
          params: [],
          number: null,
          text: 'Active session summary',
        },
        {
          key: 'sessions_total',
          tag: 'en',
          params: ['count'],
          number: 'count',
          text: {
            one: '[[:count]] session',
            other: '[[:count]] sessions',
          },
        },
      ],
      nouns: [
        {
          key: 'session',
          tag: 'en',
          title: 'Sessions',
          forms: { one: 'session', other: 'sessions' },
        },
        {
          key: 'device',
          tag: 'ru',
          title: 'Устройства',
          forms: {
            one: 'устройство',
            few: 'устройства',
            many: 'устройств',
          },
        },
        {
          key: 'entry',
          tag: 'ja',
          title: '項目',
          forms: { other: '件' },
        },
      ],
    })

    expect(texts.string('session')).toBe('Active session summary')
    expect(texts.nounHeading('session')).toBe('Sessions')
    expect(texts.nounSingle('session')).toBe('session')
    expect(texts.nounForCount('session', 1)).toBe('session')
    expect(texts.nounForCount('session', 21)).toBe('sessions')
    expect(texts.string('sessions_total', { count: '21' }, 21)).toBe(
      '21 sessions',
    )

    expect(texts.nounHeading('device')).toBe('Устройства')
    expect(texts.nounSingle('device')).toBe('устройство')
    expect(texts.nounForCount('device', 2)).toBe('устройства')
    expect(texts.nounForCount('device', 5)).toBe('устройств')
    expect(texts.nounForCount('device', 21)).toBe('устройство')

    expect(texts.nounHeading('entry')).toBe('項目')
    expect(texts.nounSingle('entry')).toBe('件')
    expect(texts.nounForCount('entry', 3)).toBe('件')
  })

  it('renders parameterized and counted phrases with explicit values and propagates call errors', () => {
    const scopes = new ScopeManager()
    const texts = pageTranslations(scopes)
    const page = scopes.openPage('params_page')

    page.data.set(PAGE_TRANSLATIONS_SLOT, {
      strings: [
        {
          key: 'signed_in_as',
          tag: 'en',
          params: ['name'],
          number: null,
          text: 'Signed in as [[:name]]',
        },
        {
          key: 'plain_heading',
          tag: 'en',
          params: [],
          number: null,
          text: 'Settings',
        },
        {
          key: 'results_total',
          tag: 'en',
          params: ['count'],
          number: 'count',
          text: {
            one: '[[:count]] result',
            other: '[[:count]] results',
          },
        },
        {
          key: 'missing_counted',
          tag: null,
          params: ['count'],
          number: 'count',
          text: null,
        },
      ],
      nouns: [
        {
          key: 'result',
          tag: 'en',
          title: 'Results',
          forms: { one: 'result', other: 'results' },
        },
      ],
    })

    expect(texts.string('signed_in_as', { name: 'Ada' })).toBe(
      'Signed in as Ada',
    )
    expect(texts.string('results_total', { count: '1,234' }, 1234)).toBe(
      '1,234 results',
    )
    expect(texts.string('results_total', { count: '1' }, 1)).toBe('1 result')
    expect(texts.string('missing_counted', { count: '2' }, 2)).toBe(
      'missing_counted',
    )

    expect(() => texts.string('signed_in_as')).toThrow(TypeError)
    expect(() => texts.string('plain_heading', { extra: 'value' })).toThrow(
      TypeError,
    )
    expect(() => texts.string('plain_heading', {}, 1)).toThrow(TypeError)
    expect(() => texts.string('results_total', { count: '2' })).toThrow(
      TypeError,
    )
    expect(() => texts.string('missing_counted', { count: '2' })).toThrow(
      TypeError,
    )

    expect(() => texts.string('results_total', { count: '1.5' }, 1.5)).toThrow(
      RangeError,
    )
    expect(() => texts.nounForCount('result', 1.5)).toThrow(RangeError)
    expect(() => texts.nounForCount('result', Number.NaN)).toThrow(RangeError)
  })

  it('drops the whole bundle on unreadable replacements and recovers on a valid replacement', () => {
    const scopes = new ScopeManager()
    const texts = pageTranslations(scopes)
    const page = scopes.openPage('validation_page')

    const validString = {
      key: 'title',
      tag: 'en',
      params: [],
      number: null,
      text: 'Initial title',
    }
    const validNoun = {
      key: 'session',
      tag: 'en',
      title: 'Sessions',
      forms: { one: 'session', other: 'sessions' },
    }
    const inheritedForms = Object.create({
      one: 'session',
      other: 'sessions',
    }) as Record<string, string>

    const invalidBundles: readonly [label: string, payload: unknown][] = [
      ['primitive string', 'not-an-object'],
      ['missing nouns array', { strings: [validString] }],
      ['missing strings array', { nouns: [validNoun] }],
      ['non-array strings', { strings: {}, nouns: [validNoun] }],
      [
        'duplicate key in strings',
        {
          strings: [validString, { ...validString, text: 'Duplicate' }],
          nouns: [validNoun],
        },
      ],
      [
        'duplicate key in nouns',
        {
          strings: [validString],
          nouns: [validNoun, { ...validNoun, title: 'Duplicate' }],
        },
      ],
      [
        'invalid tag on simple string',
        {
          strings: [{ ...validString, tag: 'bad_tag' }],
          nouns: [validNoun],
        },
      ],
      [
        'invalid tag on counted string',
        {
          strings: [
            {
              key: 'title',
              tag: 'EN',
              params: ['count'],
              number: 'count',
              text: { one: '1', other: '2' },
            },
          ],
          nouns: [validNoun],
        },
      ],
      [
        'invalid tag on noun',
        {
          strings: [validString],
          nouns: [{ ...validNoun, tag: '' }],
        },
      ],
      [
        'missing required form on counted string',
        {
          strings: [
            {
              key: 'title',
              tag: 'ru',
              params: ['count'],
              number: 'count',
              text: { one: '1', few: '2' },
            },
          ],
          nouns: [validNoun],
        },
      ],
      [
        'missing required form on noun',
        {
          strings: [validString],
          nouns: [{ ...validNoun, forms: { one: 'session' } }],
        },
      ],
      [
        'inherited prototype forms on noun',
        {
          strings: [validString],
          nouns: [{ ...validNoun, forms: inheritedForms }],
        },
      ],
      [
        'null tag with non-null string text',
        {
          strings: [{ ...validString, tag: null, text: 'Unexpected' }],
          nouns: [validNoun],
        },
      ],
      [
        'null tag with non-null counted text',
        {
          strings: [
            {
              key: 'title',
              tag: null,
              params: ['count'],
              number: 'count',
              text: { one: '1', other: '2' },
            },
          ],
          nouns: [validNoun],
        },
      ],
      [
        'non-null tag with null string text',
        {
          strings: [{ ...validString, text: null }],
          nouns: [validNoun],
        },
      ],
      [
        'non-null tag with null counted text',
        {
          strings: [
            {
              key: 'title',
              tag: 'en',
              params: ['count'],
              number: 'count',
              text: null,
            },
          ],
          nouns: [validNoun],
        },
      ],
      [
        'null tag with non-null noun title',
        {
          strings: [validString],
          nouns: [{ ...validNoun, tag: null, forms: null }],
        },
      ],
      [
        'null tag with non-null noun forms',
        {
          strings: [validString],
          nouns: [{ ...validNoun, tag: null, title: null }],
        },
      ],
      [
        'non-null tag with null noun title',
        {
          strings: [validString],
          nouns: [{ ...validNoun, title: null }],
        },
      ],
      [
        'non-null tag with null noun forms',
        {
          strings: [validString],
          nouns: [{ ...validNoun, forms: null }],
        },
      ],
      [
        'simple string with forms map instead of text',
        {
          strings: [
            { ...validString, text: { one: 'session', other: 'sessions' } },
          ],
          nouns: [validNoun],
        },
      ],
      [
        'counted string with plain text instead of forms map',
        {
          strings: [
            {
              key: 'title',
              tag: 'en',
              params: ['count'],
              number: 'count',
              text: 'Plain text',
            },
          ],
          nouns: [validNoun],
        },
      ],
    ]

    for (const [label, invalid] of invalidBundles) {
      page.data.set(PAGE_TRANSLATIONS_SLOT, {
        strings: [validString],
        nouns: [validNoun],
      })
      expect(texts.string('title'), `${label}: before`).toBe('Initial title')
      expect(texts.nounHeading('session'), `${label}: before`).toBe('Sessions')

      page.data.set(PAGE_TRANSLATIONS_SLOT, invalid)
      expect(texts.string('title'), `${label}: string`).toBeUndefined()
      expect(texts.nounHeading('session'), `${label}: heading`).toBeUndefined()
      expect(texts.nounSingle('session'), `${label}: single`).toBeUndefined()
      expect(
        texts.nounForCount('session', 1),
        `${label}: count`,
      ).toBeUndefined()
    }

    page.data.set(PAGE_TRANSLATIONS_SLOT, {
      strings: [{ ...validString, text: 'Recovered title' }],
      nouns: [{ ...validNoun, title: 'Recovered sessions' }],
    })
    expect(texts.string('title')).toBe('Recovered title')
    expect(texts.nounHeading('session')).toBe('Recovered sessions')
    expect(texts.nounSingle('session')).toBe('session')
    expect(texts.nounForCount('session', 2)).toBe('sessions')
  })

  it('tracks one computed consumer across replacements and pages, parses once per change, and isolates tabs', () => {
    const tabA = new ScopeManager()
    const tabB = new ScopeManager()
    const textsA = pageTranslations(tabA)
    const textsB = pageTranslations(tabB)

    expect(Object.isFrozen(textsA)).toBe(true)

    const placeholder = computedSignal(
      () => textsA.string('search_placeholder') ?? 'Fallback search',
    )
    const heading = computedSignal(
      () => textsA.nounHeading('session') ?? 'Fallback sessions',
    )
    const observed: string[] = []
    const stop = subscribeSignal(placeholder, (value) => {
      observed.push(value)
    })

    expect(placeholder.get()).toBe('Fallback search')
    expect(heading.get()).toBe('Fallback sessions')

    let bundleReads = 0
    const firstBundle = {
      get strings() {
        bundleReads += 1

        return [
          {
            key: 'search_placeholder',
            tag: 'en',
            params: [],
            number: null,
            text: 'Search users',
          },
        ]
      },
      nouns: [
        {
          key: 'session',
          tag: 'en',
          title: 'Sessions',
          forms: { one: 'session', other: 'sessions' },
        },
      ],
    }

    const pageA = tabA.openPage('users')
    pageA.data.set(PAGE_TRANSLATIONS_SLOT, firstBundle)

    expect(placeholder.get()).toBe('Search users')
    expect(heading.get()).toBe('Sessions')
    expect(textsA.string('search_placeholder')).toBe('Search users')
    expect(textsA.nounSingle('session')).toBe('session')
    expect(textsA.nounForCount('session', 2)).toBe('sessions')
    expect(bundleReads).toBe(1)

    pageA.data.set(PAGE_TRANSLATIONS_SLOT, {
      strings: [
        {
          key: 'search_placeholder',
          tag: 'ru',
          params: [],
          number: null,
          text: 'Поиск пользователей',
        },
      ],
      nouns: [
        {
          key: 'session',
          tag: 'ru',
          title: 'Сессии',
          forms: { one: 'сессия', few: 'сессии', many: 'сессий' },
        },
      ],
    })
    expect(placeholder.get()).toBe('Поиск пользователей')
    expect(heading.get()).toBe('Сессии')

    const pageB = tabA.openPage('settings')
    expect(placeholder.get()).toBe('Fallback search')
    expect(heading.get()).toBe('Fallback sessions')

    pageB.data.set(PAGE_TRANSLATIONS_SLOT, {
      strings: [
        {
          key: 'search_placeholder',
          tag: 'en',
          params: [],
          number: null,
          text: 'Filter settings',
        },
      ],
      nouns: [],
    })
    expect(placeholder.get()).toBe('Filter settings')
    expect(heading.get()).toBe('Fallback sessions')
    expect(observed).toEqual([
      'Search users',
      'Поиск пользователей',
      'Fallback search',
      'Filter settings',
    ])
    stop()

    const otherTabPage = tabB.openPage('users')
    otherTabPage.data.set(PAGE_TRANSLATIONS_SLOT, {
      strings: [
        {
          key: 'search_placeholder',
          tag: 'de',
          params: [],
          number: null,
          text: 'Benutzer suchen',
        },
      ],
      nouns: [
        {
          key: 'session',
          tag: 'de',
          title: 'Sitzungen',
          forms: { one: 'Sitzung', other: 'Sitzungen' },
        },
      ],
    })

    expect(textsB.string('search_placeholder')).toBe('Benutzer suchen')
    expect(textsB.nounHeading('session')).toBe('Sitzungen')
    expect(placeholder.get()).toBe('Filter settings')

    tabB.dropPage()
    expect(textsB.string('search_placeholder')).toBeUndefined()
    expect(textsA.string('search_placeholder')).toBe('Filter settings')
  })
})
