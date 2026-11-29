import { createApp } from 'vue'
import {
  ActionLifecycle,
  bindAvailableLanguagesScope,
  bindBrowserLanguages,
  bindLanguageChoiceState,
  bindSessionScope,
  bindTabLanguageState,
  bindThemeState,
  hilosAvailableLanguages,
  ScopeManager,
  sessionUserId,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_LANGUAGES_STATE,
  type HilosConnection,
  type HilosTabLanguage,
} from '@hilos/core/base'

import PopupGeometryFixture from './PopupGeometryFixture.vue'

const tabLanguage: HilosTabLanguage = {
  languageId: 1,
  languageCode: 'en',
  rtl: false,
  localeId: 1,
  localeCode: 'en_GB',
  formats: {
    date: 'DD/MM/YYYY',
    time: 'HH:mm',
    number: '1,234.56',
    phone: '+44 20 7946 0991',
    address: 'Street, City',
    measurement: 'metric',
    collation: 'und',
    firstWeekday: 1,
  },
}

// Feed the real SDK bindings the same inputs they receive at startup.
const listeners = new Map<string, Set<(payload: unknown) => void>>()
const connection = {
  state: 'connected',
  sendAction: () => false,
  subscribeToGroup: () => true,
  on(event: string, listener: (payload: unknown) => void): () => void {
    const callbacks = listeners.get(event) ?? new Set()
    callbacks.add(listener)
    listeners.set(event, callbacks)

    return () => {
      callbacks.delete(listener)
    }
  },
} as unknown as HilosConnection

function receive(type: string, data: unknown): void {
  for (const listener of listeners.get('projectSignal') ?? []) {
    listener({ type, data })
  }
}

const scopes = new ScopeManager()
const actions = new ActionLifecycle(connection)
bindSessionScope(connection, scopes)
const releaseTabLanguage = bindTabLanguageState(connection)
const releaseLanguageChoice = bindLanguageChoiceState(connection, actions)
const releaseBrowserLanguages = bindBrowserLanguages()
const releaseTheme = bindThemeState(connection, scopes, actions)
bindAvailableLanguagesScope(
  connection,
  hilosAvailableLanguages,
  sessionUserId(scopes),
)

receive(SIGNAL_HANDSHAKE_RESPONSE, {
  entities: { currentUser: null },
  data: {
    tabLanguage,
    languageChoice: null,
    themeSettings: { switchingEnabled: true, defaultTheme: 'light' },
  },
})
receive(SIGNAL_LANGUAGES_STATE, {
  languages: [
    {
      id: 1,
      code: 'en',
      nativeName: 'English',
      locales: [
        {
          id: 1,
          code: 'en_GB',
          countryCode: 'gb',
          countryName: 'United Kingdom',
        },
      ],
    },
  ],
})

const app = createApp(PopupGeometryFixture)
app.onUnmount(() => {
  releaseTheme()
  releaseBrowserLanguages()
  releaseLanguageChoice()
  releaseTabLanguage()
  hilosAvailableLanguages.clear()
  listeners.clear()
})
app.mount('#app')
