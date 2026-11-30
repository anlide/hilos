import { afterEach, describe, expect, it } from 'vitest'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  hilosAvailableLanguages,
  type HilosAvailableLanguage,
} from '../../src/language/availableLanguages.js'
import {
  formatHilosLanguageLabel,
  hilosLanguageMenu,
  LANGUAGE_MENU_COPY,
  resolveLanguageMenu,
  suggestBrowserLanguages,
} from '../../src/language/languageMenu.js'
import {
  bindTabLanguageState,
  type HilosTabLanguage,
} from '../../src/language/tabLanguageState.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../../src/protocol/constants.js'
import { type ProjectSignal } from '../../src/base/index.js'

const english: HilosAvailableLanguage = {
  id: 1,
  code: 'en',
  nativeName: 'English',
  locales: [
    { id: 10, code: 'en-US', countryCode: 'us', countryName: 'United States' },
    { id: 11, code: 'en-GB', countryCode: 'gb', countryName: 'United Kingdom' },
    { id: 12, code: 'en', countryCode: null, countryName: null },
  ],
}

const russian: HilosAvailableLanguage = {
  id: 2,
  code: 'ru',
  nativeName: 'Русский',
  locales: [
    { id: 20, code: 'ru-UA', countryCode: 'ua', countryName: 'Ukraine' },
    { id: 21, code: 'ru-RU', countryCode: 'ru', countryName: 'Russia' },
  ],
}

const german: HilosAvailableLanguage = {
  id: 3,
  code: 'de',
  nativeName: 'Deutsch',
  locales: [
    { id: 30, code: 'de-DE', countryCode: 'de', countryName: 'Germany' },
  ],
}

const mockLanguages: readonly HilosAvailableLanguage[] = [
  english,
  russian,
  german,
]

const tabEnglish: HilosTabLanguage = {
  languageId: 1,
  languageCode: 'en',
  rtl: false,
  localeId: null,
  localeCode: null,
  formats: {
    date: 'MM/DD/YYYY',
    time: 'hh:mm:ss A',
    number: '1,000.00',
    phone: '+X (XXX) XXX-XXXX',
    address: 'House Street, City, Region Index',
    measurement: 'imperial',
    collation: 'und',
    firstWeekday: 0,
  },
}

describe('languageMenu', () => {
  it('exposes shared copy and label formatter', () => {
    expect(LANGUAGE_MENU_COPY).toEqual({
      menu: 'Language',
      allLanguages: 'All languages…',
    })
    expect(formatHilosLanguageLabel('English')).toBe('Language: English')
    expect(formatHilosLanguageLabel('Русский')).toBe('Language: Русский')
  })

  it('suggestBrowserLanguages does not drop the current language', () => {
    const tags = ['ru-UA', 'uk', 'en-US', 'de-CH']
    const suggestions = suggestBrowserLanguages(tags, mockLanguages)

    expect(suggestions).toEqual([
      {
        language: russian,
        locale: russian.locales[0],
      },
      {
        language: english,
        locale: english.locales[0],
      },
      {
        language: german,
        locale: null,
      },
    ])
  })

  it('resolves layout mockup example with active English and browser suggestions', () => {
    // English default, Russian with available ru-UA, German without de-CH, uk not in list.
    // Browser tags: ['ru-UA', 'uk', 'en-US', 'de-CH'].
    // Tab English without locale variant.
    const tags = ['ru-UA', 'uk', 'en-US', 'de-CH']
    const menu = resolveLanguageMenu(tabEnglish, mockLanguages, tags)

    expect(menu).not.toBeNull()
    expect(menu?.label).toBe('Language: English')
    expect(menu?.current).toEqual({
      languageCode: 'en',
      name: 'English',
      countryName: null,
      flag: '',
      checked: true,
      accessibleName: 'English',
      choice: { languageId: 1, localeId: null },
    })
    expect(menu?.suggestions).toEqual([
      {
        languageCode: 'ru',
        name: 'Русский',
        countryName: 'Ukraine',
        flag: '🇺🇦',
        checked: false,
        accessibleName: 'Русский, Ukraine',
        choice: { languageId: 2, localeId: 20 },
      },
      {
        languageCode: 'de',
        name: 'Deutsch',
        countryName: null,
        flag: '',
        checked: false,
        accessibleName: 'Deutsch',
        choice: { languageId: 3, localeId: null },
      },
    ])
  })

  it('populates flag and country name when active tab has a locale variant', () => {
    const tabEnGb: HilosTabLanguage = {
      ...tabEnglish,
      localeId: 11,
      localeCode: 'en-GB',
    }
    const tags = ['ru-UA', 'uk', 'en-US', 'de-CH']
    const menu = resolveLanguageMenu(tabEnGb, mockLanguages, tags)

    expect(menu?.current).toEqual({
      languageCode: 'en',
      name: 'English',
      countryName: 'United Kingdom',
      flag: '🇬🇧',
      checked: true,
      accessibleName: 'English, United Kingdom',
      choice: { languageId: 1, localeId: 11 },
    })
  })

  it('does not repeat current language in suggestions under a different variant', () => {
    const tags = ['en-US', 'ru-UA', 'en-GB']
    const menu = resolveLanguageMenu(tabEnglish, mockLanguages, tags)

    expect(menu?.suggestions).toEqual([
      {
        languageCode: 'ru',
        name: 'Русский',
        countryName: 'Ukraine',
        flag: '🇺🇦',
        checked: false,
        accessibleName: 'Русский, Ukraine',
        choice: { languageId: 2, localeId: 20 },
      },
    ])
  })

  it('first tag for a language wins (de-CH before de-DE yields German without region)', () => {
    const tags = ['de-CH', 'de-DE']
    const menu = resolveLanguageMenu(tabEnglish, mockLanguages, tags)

    expect(menu?.suggestions).toEqual([
      {
        languageCode: 'de',
        name: 'Deutsch',
        countryName: null,
        flag: '',
        checked: false,
        accessibleName: 'Deutsch',
        choice: { languageId: 3, localeId: null },
      },
    ])
  })

  it('yields language without region for an unavailable variant', () => {
    const tags = ['de-CH']
    const menu = resolveLanguageMenu(tabEnglish, mockLanguages, tags)

    expect(menu?.suggestions).toEqual([
      {
        languageCode: 'de',
        name: 'Deutsch',
        countryName: null,
        flag: '',
        checked: false,
        accessibleName: 'Deutsch',
        choice: { languageId: 3, localeId: null },
      },
    ])
  })

  it('handles zh-Hant-TW, es-419, wildcard and unreadable tags', () => {
    const chinese: HilosAvailableLanguage = {
      id: 4,
      code: 'zh',
      nativeName: '繁體中文',
      locales: [
        { id: 40, code: 'zh-TW', countryCode: 'tw', countryName: 'Taiwan' },
      ],
    }
    const spanish: HilosAvailableLanguage = {
      id: 5,
      code: 'es',
      nativeName: 'Español',
      locales: [
        { id: 50, code: 'es-ES', countryCode: 'es', countryName: 'Spain' },
      ],
    }
    const tags = ['zh-Hant-TW', 'es-419', '*', 'garbage_123', '???', '12']
    const suggestions = suggestBrowserLanguages(tags, [
      ...mockLanguages,
      chinese,
      spanish,
    ])

    expect(suggestions).toEqual([
      {
        language: chinese,
        locale: chinese.locales[0],
      },
      {
        language: spanish,
        locale: null,
      },
    ])
  })

  it('uses tab languageCode and empty suggestions when languages list is null', () => {
    const menu = resolveLanguageMenu(tabEnglish, null, ['ru-UA', 'de-DE'])

    expect(menu).toEqual({
      label: 'Language: en',
      current: {
        languageCode: 'en',
        name: 'en',
        countryName: null,
        flag: '',
        checked: true,
        accessibleName: 'en',
        choice: { languageId: 1, localeId: null },
      },
      suggestions: [],
    })
  })

  it('uses languageCode when tab language is not in available languages', () => {
    const unknownTab: HilosTabLanguage = {
      ...tabEnglish,
      languageId: 99,
      languageCode: 'it',
    }
    const menu = resolveLanguageMenu(unknownTab, mockLanguages, ['ru-UA'])

    expect(menu?.current).toEqual({
      languageCode: 'it',
      name: 'it',
      countryName: null,
      flag: '',
      checked: true,
      accessibleName: 'it',
      choice: { languageId: 99, localeId: null },
    })
    expect(menu?.suggestions).toEqual([
      {
        languageCode: 'ru',
        name: 'Русский',
        countryName: 'Ukraine',
        flag: '🇺🇦',
        checked: false,
        accessibleName: 'Русский, Ukraine',
        choice: { languageId: 2, localeId: 20 },
      },
    ])
  })

  it('chooses the variant a row shows, or the language alone', () => {
    const tags = ['ru-UA', 'de-CH']
    const suggested = resolveLanguageMenu(tabEnglish, mockLanguages, tags)
    const atGb = resolveLanguageMenu(
      { ...tabEnglish, localeId: 11, localeCode: 'en-GB' },
      mockLanguages,
      tags,
    )
    const atNoCountry = resolveLanguageMenu(
      { ...tabEnglish, localeId: 12, localeCode: 'en' },
      mockLanguages,
      tags,
    )

    expect(suggested?.suggestions.map((row) => row.choice)).toEqual([
      { languageId: 2, localeId: 20 },
      { languageId: 3, localeId: null },
    ])
    expect(atGb?.current.choice).toEqual({ languageId: 1, localeId: 11 })
    expect(atNoCountry?.current.choice).toEqual({
      languageId: 1,
      localeId: null,
    })
  })

  it('keeps a region whose country has a code even when its name is missing', () => {
    const unnamed = {
      ...german,
      locales: [{ ...german.locales[0], countryName: null }],
    }
    const row = resolveLanguageMenu(tabEnglish, [unnamed], ['de-DE'])
      ?.suggestions[0]

    expect(row?.accessibleName).toBe('Deutsch')
    expect(row?.flag).toBe('🇩🇪')
    expect(row?.choice).toEqual({ languageId: 3, localeId: 30 })
  })

  it('returns null when tab is null', () => {
    expect(resolveLanguageMenu(null, mockLanguages, ['ru-UA'])).toBeNull()
  })

  describe('hilosLanguageMenu signal', () => {
    let unbindTab: (() => void) | null = null

    function fakeConnection() {
      const listeners = new Set<(signal: ProjectSignal) => void>()
      return {
        on(
          event: string,
          listener: (signal: ProjectSignal) => void,
        ): () => void {
          if (event === 'projectSignal') {
            listeners.add(listener)
          }
          return () => {
            listeners.delete(listener)
          }
        },
        emit(type: string, data: unknown): void {
          for (const listener of listeners) {
            listener({ type, data } as ProjectSignal)
          }
        },
      }
    }

    afterEach(() => {
      unbindTab?.()
      unbindTab = null
      hilosAvailableLanguages.clear()
    })

    it('recomputes when tab language, available languages, or browser languages change', () => {
      const conn = fakeConnection()
      unbindTab = bindTabLanguageState(conn as unknown as HilosConnection)

      expect(hilosLanguageMenu.get()).toBeNull()

      conn.emit(SIGNAL_HANDSHAKE_RESPONSE, {
        data: {
          tabLanguage: {
            languageId: 1,
            languageCode: 'en',
            rtl: false,
            localeId: null,
            localeCode: null,
            formats: tabEnglish.formats,
          },
        },
      })

      // tab language is present, but available languages is null
      expect(hilosLanguageMenu.get()?.current.name).toBe('en')

      hilosAvailableLanguages.ingest(mockLanguages)

      expect(hilosLanguageMenu.get()?.current.name).toBe('English')
    })
  })
})
