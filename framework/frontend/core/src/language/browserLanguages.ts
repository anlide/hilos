import { createSignal, type ReadonlySignal } from '../state/signal.js'

/**
 * Read the languages requested by this browser without throwing.
 *
 * Checks `navigator.languages` first, falling back to `navigator.language`.
 * Returns an empty array when running outside a browser environment or
 * when no valid language strings are provided.
 */
export function readBrowserLanguages(): readonly string[] {
  try {
    if (typeof navigator === 'undefined') {
      return []
    }
    if (
      Array.isArray(navigator.languages) &&
      navigator.languages.length > 0 &&
      navigator.languages.every((tag) => typeof tag === 'string')
    ) {
      return [...navigator.languages]
    }
    if (
      typeof navigator.language === 'string' &&
      navigator.language.length > 0
    ) {
      return [navigator.language]
    }
    return []
  } catch {
    return []
  }
}

const browserLanguagesSignal = createSignal<readonly string[]>(
  readBrowserLanguages(),
)

/**
 * The languages requested by the browser, updated on 'languagechange'.
 */
export const hilosBrowserLanguages: ReadonlySignal<readonly string[]> =
  browserLanguagesSignal

/**
 * Bind browser language detection to system language change events.
 * Immediately reads the current browser languages into `hilosBrowserLanguages`,
 * then updates on the `languagechange` window event.
 *
 * @returns A cleanup function that removes the event listener.
 */
export function bindBrowserLanguages(): () => void {
  browserLanguagesSignal.set(readBrowserLanguages())

  if (
    typeof window === 'undefined' ||
    typeof window.addEventListener !== 'function'
  ) {
    return () => {}
  }

  const onLanguageChange = (): void => {
    browserLanguagesSignal.set(readBrowserLanguages())
  }

  window.addEventListener('languagechange', onLanguageChange)

  return (): void => {
    if (typeof window.removeEventListener === 'function') {
      window.removeEventListener('languagechange', onLanguageChange)
    }
  }
}
