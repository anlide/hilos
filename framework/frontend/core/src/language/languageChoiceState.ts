// The language and region a person chose, as the server told the tab on every
// handshake response: the pair the tab's language was built from, a guest's from
// the browser's session row and a signed-in person's from the account. Module
// memory is this tab's projection, not a second durable source: the server keeps
// the choice and restates it in the next response, so nothing here is replicated
// back and the browser stores no value of its own (Hilos::$rt was weighed and
// not chosen; docs/agents/framework-first.md,
// docs/agents/architecture/language-and-region.md).
import { z } from 'zod'
import {
  type ActionHandle,
  type ActionLifecycle,
} from '../connection/actionLifecycle.js'
import {
  isProjectSignalFromCurrentSocket,
  type HilosConnection,
} from '../connection/HilosConnection.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../protocol/constants.js'
import { hilosSignedIn } from '../session/signOut.js'
import { createSignal, type ReadonlySignal } from '../state/signal.js'

const LANGUAGE_CHOICE_ACTION = 'hilos_language_choice'
const GUEST_LANGUAGE_CHOICE_ACTION = 'hilos_guest_language_choice'

/** A chosen language, with the region's id null when no variant was chosen. */
export interface HilosLanguageChoice {
  readonly languageId: number
  readonly localeId: number | null
}

const languageChoiceSchema = z.object({
  languageId: z.number().int(),
  localeId: z.number().int().nullable(),
}) satisfies z.ZodType<HilosLanguageChoice>
// A response without the key or with a malformed node fails this schema and
// keeps the last answer; only a well-formed node or an explicit null replaces it.
const handshakeLanguageChoiceSchema = z.object({
  data: z.object({ languageChoice: languageChoiceSchema.nullable() }),
})

const languageChoiceSignal = createSignal<HilosLanguageChoice | null>(null)

/**
 * What the language window marks, for a guest and a signed-in person alike. It
 * is the choice as stored, even when it is not available now and the tab shows
 * another language. Null before the first response that names it, when nothing
 * was chosen, and in a project without the I18N feature.
 */
export const hilosLanguageChoice: ReadonlySignal<HilosLanguageChoice | null> =
  languageChoiceSignal

interface LanguageChoiceBinding {
  release(): void
  sendAccountChoice(choice: HilosLanguageChoice): ActionHandle
  sendGuestChoice(choice: HilosLanguageChoice): ActionHandle
}

let activeBinding: LanguageChoiceBinding | null = null

/**
 * Publish one response's choice. Every response parses into a new object, and
 * the server restates an unchanged choice, which must wake nobody.
 *
 * @param next The choice the response carried.
 */
function publish(next: HilosLanguageChoice | null): void {
  const current = languageChoiceSignal.get()
  if (
    current?.languageId === next?.languageId &&
    current?.localeId === next?.localeId
  ) {
    return
  }
  languageChoiceSignal.set(next)
}

/**
 * Ask to keep a guest's choice on this browser's session, on the application's
 * bound lifecycle. Success applies nothing here: the mark moves only by the
 * server's next handshake response. The server refuses a signed-in tab.
 *
 * @param choice The language, and the region when a variant was chosen.
 * @returns The tracked handle of the write.
 * @throws Error When no language-choice binding exists — a programming error.
 */
export function sendHilosGuestLanguageChoice(
  choice: HilosLanguageChoice,
): ActionHandle {
  if (activeBinding === null) {
    throw new Error(
      'sendHilosGuestLanguageChoice() before bindLanguageChoiceState(): bootHilos binds the language choice.',
    )
  }

  return activeBinding.sendGuestChoice(choice)
}

/**
 * Ask to keep a person's choice: the one door the header menu, the language
 * window and the profile row press. Who writes it follows the session — a
 * signed-in person's account, otherwise a guest's browser session — and the
 * server checks the choice itself. Nothing is applied here: the language, the
 * marks, `lang` and the formats move only by the server's next handshake
 * response.
 *
 * @param choice The language, and the region when a variant was chosen.
 * @returns The tracked handle of the write.
 * @throws Error When no language-choice binding exists — a programming error.
 */
export function sendHilosLanguageChoice(
  choice: HilosLanguageChoice,
): ActionHandle {
  if (activeBinding === null) {
    throw new Error(
      'sendHilosLanguageChoice() before bindLanguageChoiceState(): bootHilos binds the language choice.',
    )
  }

  return hilosSignedIn.get()
    ? activeBinding.sendAccountChoice(choice)
    : activeBinding.sendGuestChoice(choice)
}

/**
 * Bind the tab's language choice before the socket opens. The tab knows no
 * choice until its connection's first response; every later response from the
 * current socket replaces it. A second bind releases the first; the returned
 * release is idempotent, cannot undo a newer binding, and leaves the last
 * choice readable until the next bind.
 *
 * @param connection The application's one connection.
 * @param actions The application's one action reply lifecycle.
 * @returns A release for this binding's connection listener.
 */
export function bindLanguageChoiceState(
  connection: HilosConnection,
  actions: ActionLifecycle,
): () => void {
  activeBinding?.release()

  languageChoiceSignal.set(null)

  const stopSession = connection.on('projectSignal', (signal) => {
    if (
      signal.type !== SIGNAL_HANDSHAKE_RESPONSE ||
      !isProjectSignalFromCurrentSocket(signal)
    ) {
      return
    }
    const response = handshakeLanguageChoiceSchema.safeParse(signal.data)
    if (response.success) {
      publish(response.data.data.languageChoice)
    }
  })

  let bound = true
  const binding: LanguageChoiceBinding = {
    sendAccountChoice: ({ languageId, localeId }) =>
      actions.dispatch(LANGUAGE_CHOICE_ACTION, { languageId, localeId }),
    sendGuestChoice: ({ languageId, localeId }) =>
      actions.dispatch(GUEST_LANGUAGE_CHOICE_ACTION, { languageId, localeId }),
    release(): void {
      if (!bound) {
        return
      }
      bound = false
      stopSession()
      if (activeBinding === binding) {
        activeBinding = null
      }
    },
  }
  activeBinding = binding

  return binding.release
}
