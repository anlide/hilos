// Profile Language row inputs the language menu fixtures do not carry.
import type {
  HilosAvailableLanguage,
  HilosLanguageChoice,
  HilosTabLanguage,
} from '@hilos/core/base'
import { vi } from 'vitest'
import type * as Vitest from 'vitest'

import { DEFAULT_AVAILABLE_LANGUAGES } from './languageMenuFixtures.js'

export type ProfileLanguageRunner = Pick<
  typeof Vitest,
  'describe' | 'it' | 'expect'
>

export interface ProfileLanguageServer {
  readonly sendAction: ReturnType<
    typeof vi.fn<(action: string, data: unknown, requestId?: string) => boolean>
  >
  /** Every key written to the browser's local or session storage, in order. */
  readonly storageWrites: readonly string[]
  handshake(
    choice: HilosLanguageChoice | null,
    tabLanguage: HilosTabLanguage | null,
  ): void
  languages(list: readonly HilosAvailableLanguage[]): void
  impersonate(): void
}

export interface ProfileLanguageView {
  readonly root: HTMLElement
  readonly server: ProfileLanguageServer
  update(change: () => void): Promise<void>
  unmount(): Promise<void>
}

export type WithProfileLanguage = (
  steps: (view: ProfileLanguageView) => Promise<void>,
) => Promise<void>

/**
 * A browser storage that keeps nothing and remembers every key written to it.
 *
 * @param writes Where the written keys go.
 */
export function recordingStorage(writes: string[]): Storage {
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

/**
 * The menu catalog with one variant's country removed.
 *
 * @param localeCode The variant whose country the row must stop naming.
 */
export function languagesWithoutLocaleCountry(
  localeCode: string,
): HilosAvailableLanguage[] {
  return DEFAULT_AVAILABLE_LANGUAGES.map((language) => ({
    ...language,
    locales: language.locales.map((locale) =>
      locale.code === localeCode
        ? { ...locale, countryCode: null, countryName: null }
        : locale,
    ),
  }))
}
