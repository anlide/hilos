import { afterEach, describe, expect, it } from 'vitest'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  hilosAvailableLanguages,
  type HilosAvailableLanguage,
} from '../../src/language/availableLanguages.js'
import { bindBrowserLanguages } from '../../src/language/browserLanguages.js'
import {
  closeLanguageWindow,
  hilosLanguageWindowContent,
  hilosLanguageWindowView,
  LANGUAGE_WINDOW_COPY,
  languageWindowMark,
  openLanguageWindow,
  resolveLanguageWindow,
  showLanguageWindowView,
} from '../../src/language/languageWindow.js'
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
    { id: 10, code: 'en', countryCode: null, countryName: null },
    { id: 11, code: 'en-US', countryCode: 'us', countryName: 'United States' },
  ],
}

const russian: HilosAvailableLanguage = {
  id: 2,
  code: 'ru',
  nativeName: 'Русский',
  locales: [
    { id: 20, code: 'ru', countryCode: null, countryName: null },
    { id: 21, code: 'ru-UA', countryCode: 'ua', countryName: 'Ukraine' },
  ],
}

const german: HilosAvailableLanguage = {
  id: 3,
  code: 'de',
  nativeName: 'Deutsch',
  locales: [{ id: 30, code: 'de', countryCode: null, countryName: null }],
}

const portuguese: HilosAvailableLanguage = {
  id: 4,
  code: 'pt',
  nativeName: 'Português',
  locales: [],
}

/** Ukrainian is asked for by the browser but is not in the list. */
const languages: readonly HilosAvailableLanguage[] = [
  english,
  russian,
  german,
  portuguese,
]

const browserTags = ['ru-UA', 'uk', 'en-US', 'de-CH']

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

describe('languageWindow', () => {
  afterEach(() => {
    closeLanguageWindow()
  })

  it('exposes the window copy', () => {
    expect(LANGUAGE_WINDOW_COPY).toEqual({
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
    })
  })

  describe('window view', () => {
    it('opens in the simple view, moves between views and closes', () => {
      expect(hilosLanguageWindowView.get()).toBeNull()

      openLanguageWindow()
      expect(hilosLanguageWindowView.get()).toBe('simple')

      showLanguageWindowView('full')
      expect(hilosLanguageWindowView.get()).toBe('full')

      showLanguageWindowView('simple')
      expect(hilosLanguageWindowView.get()).toBe('simple')

      closeLanguageWindow()
      expect(hilosLanguageWindowView.get()).toBeNull()
    })

    it('opens in the simple view again after the full one', () => {
      openLanguageWindow()
      showLanguageWindowView('full')

      openLanguageWindow()
      expect(hilosLanguageWindowView.get()).toBe('simple')

      showLanguageWindowView('full')
      closeLanguageWindow()
      openLanguageWindow()
      expect(hilosLanguageWindowView.get()).toBe('simple')
    })

    it('does not open the window from a view change', () => {
      showLanguageWindowView('full')
      expect(hilosLanguageWindowView.get()).toBeNull()
    })
  })

  describe('languageWindowMark', () => {
    it('marks nothing for a tab without a language', () => {
      expect(languageWindowMark(null)).toBeNull()
    })

    it('marks the tab language without its fitted region', () => {
      expect(languageWindowMark(tabEnglish)).toEqual({
        languageId: 1,
        localeId: null,
      })
      expect(
        languageWindowMark({
          ...tabEnglish,
          localeId: 11,
          localeCode: 'en-US',
        }),
      ).toEqual({ languageId: 1, localeId: null })
    })
  })

  describe('resolveLanguageWindow', () => {
    it('resolves the mockup example with English marked without a region', () => {
      const content = resolveLanguageWindow(
        { languageId: 1, localeId: null },
        languages,
        browserTags,
      )

      expect(content).toEqual({
        suggestions: [
          {
            languageId: 2,
            languageCode: 'ru',
            name: 'Русский',
            localeId: 21,
            countryName: 'Ukraine',
            flag: '🇺🇦',
            marked: false,
          },
          {
            languageId: 1,
            languageCode: 'en',
            name: 'English',
            localeId: 11,
            countryName: 'United States',
            flag: '🇺🇸',
            marked: false,
          },
          {
            languageId: 3,
            languageCode: 'de',
            name: 'Deutsch',
            localeId: null,
            countryName: null,
            flag: '',
            marked: false,
          },
        ],
        languages: [
          {
            languageId: 1,
            languageCode: 'en',
            name: 'English',
            marked: true,
            markedCountryName: null,
            markedWithoutRegion: true,
            variants: [
              {
                localeId: 10,
                localeCode: 'en',
                countryName: null,
                flag: '',
                pressed: false,
              },
              {
                localeId: 11,
                localeCode: 'en-US',
                countryName: 'United States',
                flag: '🇺🇸',
                pressed: false,
              },
            ],
          },
          {
            languageId: 2,
            languageCode: 'ru',
            name: 'Русский',
            marked: false,
            markedCountryName: null,
            markedWithoutRegion: false,
            variants: [
              {
                localeId: 20,
                localeCode: 'ru',
                countryName: null,
                flag: '',
                pressed: false,
              },
              {
                localeId: 21,
                localeCode: 'ru-UA',
                countryName: 'Ukraine',
                flag: '🇺🇦',
                pressed: false,
              },
            ],
          },
          {
            languageId: 3,
            languageCode: 'de',
            name: 'Deutsch',
            marked: false,
            markedCountryName: null,
            markedWithoutRegion: false,
            variants: [
              {
                localeId: 30,
                localeCode: 'de',
                countryName: null,
                flag: '',
                pressed: false,
              },
            ],
          },
          {
            languageId: 4,
            languageCode: 'pt',
            name: 'Português',
            marked: false,
            markedCountryName: null,
            markedWithoutRegion: false,
            variants: [],
          },
        ],
      })
    })

    it('marks the suggestion, the country and the variant of a marked region', () => {
      const content = resolveLanguageWindow(
        { languageId: 1, localeId: 11 },
        languages,
        browserTags,
      )

      expect(
        content?.suggestions.map((row) => [row.localeId, row.marked]),
      ).toEqual([
        [21, false],
        [11, true],
        [null, false],
      ])
      const englishRow = content?.languages[0]
      expect(englishRow?.marked).toBe(true)
      expect(englishRow?.markedCountryName).toBe('United States')
      expect(englishRow?.markedWithoutRegion).toBe(false)
      expect(
        englishRow?.variants.map((variant) => [
          variant.localeCode,
          variant.pressed,
        ]),
      ).toEqual([
        ['en', false],
        ['en-US', true],
      ])
    })

    it('names no country for a marked locale without a country', () => {
      const content = resolveLanguageWindow(
        { languageId: 1, localeId: 10 },
        languages,
        browserTags,
      )

      const englishRow = content?.languages[0]
      expect(englishRow?.markedCountryName).toBeNull()
      expect(englishRow?.markedWithoutRegion).toBe(false)
      expect(englishRow?.variants.map((variant) => variant.pressed)).toEqual([
        true,
        false,
      ])
    })

    it('marks a suggestion without a region for a mark without a region', () => {
      const content = resolveLanguageWindow(
        { languageId: 3, localeId: null },
        languages,
        ['de-CH'],
      )

      expect(content?.suggestions).toEqual([
        {
          languageId: 3,
          languageCode: 'de',
          name: 'Deutsch',
          localeId: null,
          countryName: null,
          flag: '',
          marked: true,
        },
      ])
    })

    it('keeps the current language among the suggestions', () => {
      const content = resolveLanguageWindow(
        { languageId: 1, localeId: null },
        languages,
        ['en-US'],
      )

      expect(content?.suggestions.map((row) => row.languageCode)).toEqual([
        'en',
      ])
    })

    it('marks nothing for a mark on a language outside the list', () => {
      const content = resolveLanguageWindow(
        { languageId: 99, localeId: null },
        languages,
        browserTags,
      )

      expect(content?.suggestions.map((row) => row.marked)).toEqual([
        false,
        false,
        false,
      ])
      for (const row of content?.languages ?? []) {
        expect(row.marked, row.languageCode).toBe(false)
        expect(row.markedWithoutRegion, row.languageCode).toBe(false)
        expect(
          row.variants.map((variant) => variant.pressed),
          row.languageCode,
        ).not.toContain(true)
      }
    })

    it('marks nothing without a mark', () => {
      const content = resolveLanguageWindow(null, languages, browserTags)

      expect(content?.suggestions.map((row) => row.marked)).toEqual([
        false,
        false,
        false,
      ])
      expect(content?.languages.map((row) => row.marked)).toEqual([
        false,
        false,
        false,
        false,
      ])
    })

    it('has no content before the list of languages arrives', () => {
      expect(
        resolveLanguageWindow(
          { languageId: 1, localeId: null },
          null,
          browserTags,
        ),
      ).toBeNull()
    })

    it('suggests nothing when the browser asks for no language', () => {
      const content = resolveLanguageWindow(
        { languageId: 1, localeId: null },
        languages,
        [],
      )

      expect(content?.suggestions).toEqual([])
      expect(content?.languages.map((row) => row.languageCode)).toEqual([
        'en',
        'ru',
        'de',
        'pt',
      ])
    })
  })

  describe('hilosLanguageWindowContent signal', () => {
    const originalNavigator = Object.getOwnPropertyDescriptor(
      globalThis,
      'navigator',
    )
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

    function askBrowserFor(tags: string[]): void {
      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { languages: tags },
      })
      bindBrowserLanguages()
    }

    afterEach(() => {
      unbindTab?.()
      unbindTab = null
      hilosAvailableLanguages.clear()
      if (originalNavigator !== undefined) {
        Object.defineProperty(globalThis, 'navigator', originalNavigator)
      } else {
        delete (globalThis as Record<string, unknown>).navigator
      }
    })

    it('follows the tab language, the available languages and the browser', () => {
      const conn = fakeConnection()
      unbindTab = bindTabLanguageState(conn as unknown as HilosConnection)
      askBrowserFor(['ru-UA'])

      expect(hilosLanguageWindowContent.get()).toBeNull()

      hilosAvailableLanguages.ingest(languages)

      expect(
        hilosLanguageWindowContent.get()?.languages.map((row) => row.marked),
      ).toEqual([false, false, false, false])
      expect(
        hilosLanguageWindowContent
          .get()
          ?.suggestions.map((row) => [row.languageCode, row.localeId]),
      ).toEqual([['ru', 21]])

      conn.emit(SIGNAL_HANDSHAKE_RESPONSE, {
        data: {
          tabLanguage: { ...tabEnglish, localeId: 11, localeCode: 'en-US' },
        },
      })

      const marked = hilosLanguageWindowContent.get()?.languages[0]
      expect(marked?.languageCode).toBe('en')
      expect(marked?.marked).toBe(true)
      expect(marked?.markedWithoutRegion).toBe(true)

      askBrowserFor(['de-CH'])

      expect(
        hilosLanguageWindowContent
          .get()
          ?.suggestions.map((row) => [row.languageCode, row.localeId]),
      ).toEqual([['de', null]])

      hilosAvailableLanguages.clear()

      expect(hilosLanguageWindowContent.get()).toBeNull()
    })
  })
})
