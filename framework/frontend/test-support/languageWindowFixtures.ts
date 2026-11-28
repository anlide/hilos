// LanguageWindow-only installation over the LanguageMenu transport: the same real
// boot binding and raw frames, with an installation that has a region-less
// locale, a language without one and a language with no locale at all.
import {
  hilosAvailableLanguages,
  type HilosAvailableLanguage,
} from '@hilos/core/base'
import { vi } from 'vitest'

import {
  withLanguageMenuState,
  type LanguageMenuInput,
  type LanguageMenuRunner,
  type LanguageMenuServer,
} from './languageMenuFixtures.js'

export type LanguageWindowRunner = LanguageMenuRunner

export interface LanguageWindowInput extends Omit<
  LanguageMenuInput,
  'languages' | 'shell'
> {
  /** The installation's languages; null sends no list until a case sends one. */
  languages?: readonly HilosAvailableLanguage[] | null
}

export interface LanguageWindowServer extends LanguageMenuServer {
  /** Every key written to the browser's local or session storage, in order. */
  readonly storageWrites: readonly string[]
}

export interface LanguageWindowView {
  readonly root: HTMLElement
  readonly server: LanguageWindowServer
  update(change: () => void): Promise<void>
  settle(): Promise<void>
  advance(milliseconds: number): Promise<void>
  unmount(): Promise<void>
}

export type WithLanguageWindow = (
  input: LanguageWindowInput,
  steps: (view: LanguageWindowView) => Promise<void>,
) => Promise<void>

/** English with a region-less locale, Russian without one, Portuguese with none at all. */
export const WINDOW_LANGUAGES: readonly HilosAvailableLanguage[] = [
  {
    id: 1,
    code: 'en',
    nativeName: 'English',
    locales: [
      { id: 10, code: 'en', countryCode: null, countryName: null },
      {
        id: 11,
        code: 'en_US',
        countryCode: 'us',
        countryName: 'United States',
      },
    ],
  },
  {
    id: 2,
    code: 'ru',
    nativeName: 'Русский',
    locales: [
      { id: 20, code: 'ru_UA', countryCode: 'ua', countryName: 'Ukraine' },
      { id: 21, code: 'ru_RU', countryCode: 'ru', countryName: 'Russia' },
    ],
  },
  {
    id: 3,
    code: 'de',
    nativeName: 'Deutsch',
    locales: [{ id: 30, code: 'de', countryCode: null, countryName: null }],
  },
  {
    id: 4,
    code: 'pt',
    nativeName: 'Português',
    locales: [],
  },
]

/**
 * A browser storage that keeps nothing and remembers every key written to it.
 *
 * @param writes Where the written keys go.
 */
function recordingStorage(writes: string[]): Storage {
  return {
    get length() {
      return 0
    },
    clear: () => {
      writes.push('*')
    },
    getItem: () => null,
    key: () => null,
    removeItem: (name: string) => {
      writes.push(name)
    },
    setItem: (name: string) => {
      writes.push(name)
    },
  }
}

export async function withLanguageWindowState(
  input: LanguageWindowInput,
  steps: (server: LanguageWindowServer) => Promise<void>,
): Promise<void> {
  await withLanguageMenuState(
    {
      ...input,
      languages: input.languages ?? WINDOW_LANGUAGES,
      beforeMount(server) {
        if (input.languages === null) {
          hilosAvailableLanguages.clear()
        }
        input.beforeMount?.(server)
      },
    },
    async (server) => {
      const storageWrites: string[] = []
      vi.stubGlobal('localStorage', recordingStorage(storageWrites))
      vi.stubGlobal('sessionStorage', recordingStorage(storageWrites))
      await steps(Object.assign(server, { storageWrites }))
    },
  )
}
