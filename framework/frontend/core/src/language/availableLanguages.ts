import { z } from 'zod'
import { type HilosConnection } from '../connection/HilosConnection.js'
import { createSignal, type ReadonlySignal } from '../state/signal.js'
import { translatedGroupsOf } from './translatedGroups.js'

/** The singleton group carrying the languages available to every tab. */
export const LANGUAGES_GROUP = 'hilos_languages'

/** The live replacement for the complete list sent on join. */
export const SIGNAL_LANGUAGES_STATE = 'hilos_languages_state'

export const availableLocaleSchema = z.looseObject({
  id: z.number().int(),
  code: z.string(),
  countryCode: z.string().nullable(),
  countryName: z.string().nullable(),
})

export const availableLanguageSchema = z.looseObject({
  id: z.number().int(),
  code: z.string(),
  nativeName: z.string(),
  locales: z.array(availableLocaleSchema),
})

export const availableLanguagesSchema = z.looseObject({
  languages: z.array(availableLanguageSchema),
})

/** The schema used by the connection to parse live updates. */
export const LANGUAGES_SIGNAL_SCHEMAS = {
  [SIGNAL_LANGUAGES_STATE]: availableLanguagesSchema,
}

export type HilosAvailableLocale = z.infer<typeof availableLocaleSchema>
export type HilosAvailableLanguage = z.infer<typeof availableLanguageSchema>

export interface HilosAvailableLanguagesStore {
  /** The latest complete list, or null until the server has supplied one. */
  readonly languages: ReadonlySignal<readonly HilosAvailableLanguage[] | null>
  ingest(list: readonly HilosAvailableLanguage[]): void
  clear(): void
}

export function createHilosAvailableLanguagesStore(): HilosAvailableLanguagesStore {
  const languages = createSignal<readonly HilosAvailableLanguage[] | null>(null)

  return {
    languages,
    ingest(list) {
      languages.set(list)
    },
    clear() {
      languages.set(null)
    },
  }
}

/** The application-wide list fed by the languages group. */
export const hilosAvailableLanguages = createHilosAvailableLanguagesStore()

/**
 * Follow the languages group for guests and signed-in users. Register before
 * opening the socket so the join can follow the current socket's handshake
 * response naming a tab language. The list stays readable until a fresh one
 * arrives, through a change of person, a lost socket and a refusal alike.
 *
 * @param connection The application's Hilos connection.
 * @param store The list to feed, usually {@link hilosAvailableLanguages}.
 * @param userId The session's current user id signal.
 */
export function bindAvailableLanguagesScope(
  connection: HilosConnection,
  store: HilosAvailableLanguagesStore,
  userId: ReadonlySignal<number | null>,
): void {
  translatedGroupsOf(connection, userId).open({
    name: LANGUAGES_GROUP,
    label: 'languages',
    accept(payload) {
      const snapshot = availableLanguagesSchema.safeParse(payload)
      if (!snapshot.success) {
        console.warn(
          '[hilos] languages group answered with an unreadable snapshot',
          snapshot.error,
        )
        return
      }
      store.ingest(snapshot.data.languages)
    },
  })
  connection.on('projectSignal', (signal) => {
    if (signal.type === SIGNAL_LANGUAGES_STATE) {
      store.ingest(
        (signal.data as z.infer<typeof availableLanguagesSchema>).languages,
      )
    }
  })
}
