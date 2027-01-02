// Read-only access to the strings that many pages share, delivered by the
// public strings groups of the translation catalog. They live apart from the
// page: a navigation neither drops them nor asks for them again. Module memory
// is this tab's projection of what the server sent, not a second durable
// source, as with the tab's language beside it (tabLanguageState.ts).
//
// SCAFFOLD: no screen caller yet; the application header begins reading shared
// strings through groupTranslations() in HIL-3003.

import { z } from 'zod'
import { type HilosConnection } from '../connection/HilosConnection.js'
import {
  createSignal,
  type ReadonlySignal,
  type WritableSignal,
} from '../state/signal.js'
import { translatedGroupsOf } from './translatedGroups.js'
import {
  indexTranslatedStrings,
  renderTranslatedString,
  translatedStringSchema,
  type HilosTranslatedString,
} from './translatedText.js'

/** Head of a strings group's full name; the group's catalog key follows it. */
const STRINGS_GROUP_PREFIX = 'hilos_strings:'

const stringsGroupPayloadSchema = z.object({
  strings: z.array(translatedStringSchema),
})

/**
 * Read-only access to the strings of one shared group. The method reads the
 * group's latest answer and returns `undefined` while there is none, when it is
 * empty or unreadable, and for a key it does not hold.
 */
export interface HilosGroupTranslations {
  /**
   * Render a string of the group, its key when it has no translation, or
   * `undefined` when the group's latest answer has no readable string under
   * `key`.
   *
   * @param key Declared string key of the group.
   * @param values Ready texts by declared parameter name, already formatted.
   * @param count Integer count for a counted phrase; omit for a simple string.
   * @throws TypeError If the supplied names or count presence disagree with the
   *   declaration.
   * @throws RangeError If a translated counted phrase receives a count that is
   *   not a safe integer.
   */
  string(
    key: string,
    values?: Readonly<Record<string, string>>,
    count?: number,
  ): string | undefined
}

type StringsIndex = ReadonlyMap<string, HilosTranslatedString>

const NO_STRINGS: StringsIndex = new Map<string, HilosTranslatedString>()

/** The groups this document has opened, by catalog key, with their strings. */
const openedGroups = new Map<string, WritableSignal<StringsIndex>>()

/** Joins a group opened while a connection is bound. */
let joinOpened:
  ((group: string, strings: WritableSignal<StringsIndex>) => void) | null = null

let activeRelease: (() => void) | null = null

function parseGroupStrings(name: string, payload: unknown): StringsIndex {
  const parsed = stringsGroupPayloadSchema.safeParse(payload)
  const strings = parsed.success
    ? indexTranslatedStrings(parsed.data.strings)
    : null
  if (strings === null) {
    console.warn(`[hilos] ${name} group answered with unreadable strings`)
    return NO_STRINGS
  }

  return strings
}

function openGroup(group: string): ReadonlySignal<StringsIndex> {
  let strings = openedGroups.get(group)
  if (strings === undefined) {
    strings = createSignal(NO_STRINGS)
    openedGroups.set(group, strings)
    joinOpened?.(group, strings)
  }

  return strings
}

/**
 * Open a shared strings group and return a read-only handle to it. The first
 * call for a group opens it for the life of the document, before or after the
 * application starts; the handles of one group share one join and one set of
 * strings. Call the handle inside a reactive derivation such as
 * `computedSignal(() => texts.string('key') ?? fallback)`: each call tracks the
 * group's latest answer.
 *
 * @param group The group's key in the translation catalog, such as `layout`.
 */
export function groupTranslations(group: string): HilosGroupTranslations {
  const strings = openGroup(group)

  return Object.freeze({
    string(
      key: string,
      values?: Readonly<Record<string, string>>,
      count?: number,
    ): string | undefined {
      const entry = strings.get().get(key)
      if (entry === undefined) {
        return undefined
      }

      return renderTranslatedString(entry, values, count)
    },
  })
}

/**
 * Feed the shared strings from the application's connection, for guests and
 * signed-in users. Register before the socket opens. The strings are public, so
 * a change of person and a lost socket keep them readable until the next
 * answer. A second bind releases the first and starts without its strings; the
 * groups opened so far stay open and join on the new connection. The returned
 * release is idempotent and leaves the last strings readable until the next
 * bind.
 *
 * @param connection The application's Hilos connection.
 * @param userId The session's current user id signal.
 * @returns A release for this binding.
 */
export function bindGroupTranslations(
  connection: HilosConnection,
  userId: ReadonlySignal<number | null>,
): () => void {
  activeRelease?.()

  const groups = translatedGroupsOf(connection, userId)
  const closings: (() => void)[] = []
  const join = (group: string, strings: WritableSignal<StringsIndex>): void => {
    const name = `${STRINGS_GROUP_PREFIX}${group}`
    closings.push(
      groups.open({
        name,
        label: name,
        accept(payload) {
          strings.set(parseGroupStrings(name, payload))
        },
      }),
    )
  }
  openedGroups.forEach((strings) => strings.set(NO_STRINGS))
  openedGroups.forEach((strings, group) => join(group, strings))
  joinOpened = join

  const release = (): void => {
    closings.splice(0).forEach((close) => close())
    if (activeRelease === release) {
      activeRelease = null
      joinOpened = null
    }
  }
  activeRelease = release

  return release
}
