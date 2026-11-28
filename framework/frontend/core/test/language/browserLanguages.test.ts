import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  bindBrowserLanguages,
  hilosBrowserLanguages,
  readBrowserLanguages,
} from '../../src/language/browserLanguages.js'

describe('browserLanguages', () => {
  const originalNavigator = Object.getOwnPropertyDescriptor(
    globalThis,
    'navigator',
  )
  const originalWindow = Object.getOwnPropertyDescriptor(globalThis, 'window')

  afterEach(() => {
    vi.restoreAllMocks()
    if (originalNavigator !== undefined) {
      Object.defineProperty(globalThis, 'navigator', originalNavigator)
    } else {
      delete (globalThis as Record<string, unknown>).navigator
    }
    if (originalWindow !== undefined) {
      Object.defineProperty(globalThis, 'window', originalWindow)
    } else {
      delete (globalThis as Record<string, unknown>).window
    }
  })

  describe('readBrowserLanguages', () => {
    it('returns an empty array when navigator is undefined', () => {
      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: undefined,
      })
      expect(readBrowserLanguages()).toEqual([])
    })

    it('returns a shallow copy of navigator.languages array', () => {
      const languages = ['en-US', 'de-DE']
      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { languages },
      })
      const result = readBrowserLanguages()
      expect(result).toEqual(['en-US', 'de-DE'])
      expect(result).not.toBe(languages)
    })

    it('falls back to [navigator.language] when languages is an empty array or missing', () => {
      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { languages: [], language: 'fr-FR' },
      })
      expect(readBrowserLanguages()).toEqual(['fr-FR'])

      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { language: 'fr-FR' },
      })
      expect(readBrowserLanguages()).toEqual(['fr-FR'])
    })

    it('returns an empty array when both languages and language are empty or invalid', () => {
      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { languages: [], language: '' },
      })
      expect(readBrowserLanguages()).toEqual([])

      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {},
      })
      expect(readBrowserLanguages()).toEqual([])
    })
  })

  describe('bindBrowserLanguages', () => {
    it('writes read languages immediately and follows languagechange event', () => {
      const listeners: ((event: Event) => void)[] = []
      const fakeWindow = {
        addEventListener: (
          type: string,
          listener: (event: Event) => void,
        ): void => {
          if (type === 'languagechange') {
            listeners.push(listener)
          }
        },
        removeEventListener: (
          type: string,
          listener: (event: Event) => void,
        ): void => {
          const index = listeners.indexOf(listener)
          if (index !== -1) {
            listeners.splice(index, 1)
          }
        },
      }
      Object.defineProperty(globalThis, 'window', {
        configurable: true,
        value: fakeWindow,
      })

      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { languages: ['en-US'] },
      })

      const unbind = bindBrowserLanguages()
      expect(hilosBrowserLanguages.get()).toEqual(['en-US'])

      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { languages: ['ru-UA', 'en'] },
      })
      for (const listener of listeners) {
        listener(new Event('languagechange'))
      }
      expect(hilosBrowserLanguages.get()).toEqual(['ru-UA', 'en'])

      unbind()

      Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { languages: ['de-DE'] },
      })
      for (const listener of listeners) {
        listener(new Event('languagechange'))
      }
      expect(hilosBrowserLanguages.get()).toEqual(['ru-UA', 'en'])
    })

    it('returns a no-op unbind when window is undefined', () => {
      Object.defineProperty(globalThis, 'window', {
        configurable: true,
        value: undefined,
      })
      const unbind = bindBrowserLanguages()
      expect(typeof unbind).toBe('function')
      expect(() => unbind()).not.toThrow()
    })
  })
})
