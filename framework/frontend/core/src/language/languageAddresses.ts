// The addresses of the languages, as the server told a tab whose language its
// page's address names (`de.example.org` speaks German) on every handshake
// response: the host of every language that has one, and the main host, where
// a choice is kept. Every other tab — on the main address, on an address whose
// language is not available, in a project without the I18N feature — is told
// null. Module memory is this tab's projection, not a second durable source: the
// server keeps the declaration and restates it in the next response, so nothing
// here is replicated back (Hilos::$rt was weighed and not chosen;
// docs/agents/framework-first.md, docs/agents/architecture/language-and-region.md).
//
// On such an address a press in the header menu or the language window ends in
// one of three moves, decided here and not by the view frameworks:
// - "choose": the address's own language or one of its variants, and every
//   press anywhere else — the ordinary choice, kept by its action;
// - "go": another language with an address of its own — the tab goes to that
//   address and keeps nothing, because the address sets the language there and
//   there is nothing to remember (the owner's word);
// - "chooseThenGo": another language without an address — the ordinary choice,
//   and after its success the tab goes to the main address, because the main
//   address is the place where a choice is kept (the owner's word, 27.11.2026).
import { z } from 'zod'
import {
  isProjectSignalFromCurrentSocket,
  type HilosConnection,
} from '../connection/HilosConnection.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../protocol/constants.js'
import { createSignal, type ReadonlySignal } from '../state/signal.js'
import { type HilosAvailableLanguage } from './availableLanguages.js'
import { type HilosLanguageChoice } from './languageChoiceState.js'
import { type HilosTabLanguage } from './tabLanguageState.js'

/** The host of every language that has one, by language code, and the main host. */
export interface HilosLanguageAddresses {
  readonly hosts: Readonly<Record<string, string>>
  readonly mainHost: string
}

const languageAddressesSchema = z.object({
  hosts: z.record(z.string(), z.string()),
  mainHost: z.string().min(1),
}) satisfies z.ZodType<HilosLanguageAddresses>
// A response without the key or with a malformed node fails this schema and
// keeps the last answer; only a well-formed node or an explicit null replaces it.
const handshakeLanguageAddressesSchema = z.object({
  data: z.object({ languageAddresses: languageAddressesSchema.nullable() }),
})

const languageAddressesSignal = createSignal<HilosLanguageAddresses | null>(
  null,
)

/**
 * The addresses of the languages, for a tab whose language its address names;
 * null before the first response that names them and on every other tab.
 */
export const hilosLanguageAddresses: ReadonlySignal<HilosLanguageAddresses | null> =
  languageAddressesSignal

/** What a press in the language menu or window does on this tab. */
export type HilosLanguageChoiceMove =
  | { kind: 'choose' }
  | { kind: 'go'; url: string }
  | { kind: 'chooseThenGo'; url: string }

/** Options of {@link bindLanguageAddressesState}. */
export interface BindLanguageAddressesOptions {
  /** Go to another address; defaults to `location.assign(url)`. */
  readonly navigate?: (url: string) => void
}

interface LanguageAddressesBinding {
  release(): void
  navigate(url: string): void
}

let activeBinding: LanguageAddressesBinding | null = null

/**
 * Compare two answers key by key: every response parses into a new object, and
 * an unchanged answer must wake nobody.
 *
 * @param left The current answer.
 * @param right The incoming answer.
 */
function sameAddresses(
  left: HilosLanguageAddresses | null,
  right: HilosLanguageAddresses | null,
): boolean {
  if (left === null || right === null) {
    return left === right
  }
  const leftCodes = Object.keys(left.hosts)

  return (
    left.mainHost === right.mainHost &&
    leftCodes.length === Object.keys(right.hosts).length &&
    leftCodes.every((code) => left.hosts[code] === right.hosts[code])
  )
}

/**
 * Publish one response's answer.
 *
 * @param next The answer the response carried.
 */
function publish(next: HilosLanguageAddresses | null): void {
  if (sameAddresses(languageAddressesSignal.get(), next)) {
    return
  }
  languageAddressesSignal.set(next)
}

/**
 * Decide what a press does. On a tab whose language its address names, another
 * language goes to its own address, or — when it has none — is chosen and then
 * goes to the main address; the address's own language and its variants, and
 * every press on any other tab, are the ordinary choice. The address keeps the
 * scheme, the port, the path, the query and the fragment; only the host changes.
 *
 * @param choice The language, and the region when a variant was chosen.
 * @param tab The tab's active language and region, or null when it has none.
 * @param addresses The addresses of the languages, or null on any other tab.
 * @param languages Available languages from the server, or null before loaded.
 * @param href The address of the tab's page.
 * @returns The move the press makes.
 */
export function languageChoiceMove(
  choice: HilosLanguageChoice,
  tab: HilosTabLanguage | null,
  addresses: HilosLanguageAddresses | null,
  languages: readonly HilosAvailableLanguage[] | null,
  href: string,
): HilosLanguageChoiceMove {
  if (
    addresses === null ||
    tab === null ||
    choice.languageId === tab.languageId
  ) {
    return { kind: 'choose' }
  }
  const chosen = languages?.find(
    (language) => language.id === choice.languageId,
  )
  if (chosen === undefined) {
    return { kind: 'choose' }
  }
  const url = new URL(href)
  const host = addresses.hosts[chosen.code]
  if (host !== undefined) {
    url.hostname = host

    return { kind: 'go', url: url.href }
  }
  url.hostname = addresses.mainHost

  return { kind: 'chooseThenGo', url: url.href }
}

/**
 * Go to another language's address, by the bound navigation.
 *
 * @param url The address to go to.
 * @throws Error When no language-address binding exists — a programming error.
 */
export function navigateToLanguageAddress(url: string): void {
  if (activeBinding === null) {
    throw new Error(
      'navigateToLanguageAddress() before bindLanguageAddressesState(): bootHilos binds the language addresses.',
    )
  }

  activeBinding.navigate(url)
}

/**
 * Bind the tab's language addresses before the socket opens. The tab knows no
 * addresses until its connection's first response; every later response from
 * the current socket replaces them. A second bind releases the first; the
 * returned release is idempotent, cannot undo a newer binding, and leaves the
 * last answer readable until the next bind.
 *
 * @param connection The application's one connection.
 * @param options How the tab goes to another address.
 * @returns A release for this binding's connection listener.
 */
export function bindLanguageAddressesState(
  connection: HilosConnection,
  options: BindLanguageAddressesOptions = {},
): () => void {
  activeBinding?.release()

  languageAddressesSignal.set(null)

  const stopSession = connection.on('projectSignal', (signal) => {
    if (
      signal.type !== SIGNAL_HANDSHAKE_RESPONSE ||
      !isProjectSignalFromCurrentSocket(signal)
    ) {
      return
    }
    const response = handshakeLanguageAddressesSchema.safeParse(signal.data)
    if (response.success) {
      publish(response.data.data.languageAddresses)
    }
  })

  let bound = true
  const binding: LanguageAddressesBinding = {
    navigate:
      options.navigate ??
      ((url) => {
        location.assign(url)
      }),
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
