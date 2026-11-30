// Profile Language row inputs and the real bindings used by its cases.
import {
  ActionLifecycle,
  bindAvailableLanguagesScope,
  bindLanguageChoiceState,
  bindTabLanguageState,
  closeLanguageWindow,
  hilosAvailableLanguages,
  sessionUserId,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_LANGUAGES_STATE,
  type ActionLifecycleSource,
  type HilosAvailableLanguage,
  type HilosConnection,
  type HilosLanguageChoice,
  type HilosTabLanguage,
  type ScopeManager,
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

interface ProfileLanguageInput {
  emit(type: string, data: unknown): void
  assignSendAction(
    sendAction: ProfileLanguageServer['sendAction'],
  ): ActionLifecycleSource
  scopes: ScopeManager
}

/** Own the profile's language bindings while the adapter runs and unmounts. */
export async function withProfileLanguageState(
  { emit, assignSendAction, scopes }: ProfileLanguageInput,
  steps: (server: ProfileLanguageServer) => Promise<void>,
): Promise<void> {
  const sendAction = vi.fn<
    (action: string, data: unknown, requestId?: string) => boolean
  >(() => true)
  const source = assignSendAction(sendAction)
  const actions = new ActionLifecycle(source)
  const connection = source as HilosConnection
  const stopChoice = bindLanguageChoiceState(connection, actions)
  const stopTabLanguage = bindTabLanguageState(connection)
  hilosAvailableLanguages.clear()
  bindAvailableLanguagesScope(
    connection,
    hilosAvailableLanguages,
    sessionUserId(scopes),
  )

  const storageWrites: string[] = []
  vi.stubGlobal('localStorage', recordingStorage(storageWrites))
  vi.stubGlobal('sessionStorage', recordingStorage(storageWrites))
  try {
    await steps({
      sendAction,
      storageWrites,
      handshake(choice, tabLanguage) {
        emit(SIGNAL_HANDSHAKE_RESPONSE, {
          entities: { currentUser: { id: 1, name: 'Ann Lee' } },
          data: { languageChoice: choice, tabLanguage },
        })
      },
      languages(list) {
        emit(SIGNAL_LANGUAGES_STATE, { languages: list })
      },
      impersonate() {
        scopes.session.data.set('impersonatedBy', { type: 'user', id: 9 })
      },
    })
  } finally {
    scopes.session.data.set('impersonatedBy', null)
    stopChoice()
    stopTabLanguage()
    // Release leaves the last answer readable. Rebinding clears it.
    bindLanguageChoiceState(connection, actions)()
    bindTabLanguageState(connection)()
    hilosAvailableLanguages.clear()
    closeLanguageWindow()
    vi.unstubAllGlobals()
  }
}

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
