import { type ActionHandle } from '../connection/actionLifecycle.js'
import { hilosPageTurn } from '../routing/pageTurn.js'
import { hilosImpersonation } from '../session/impersonation.js'
import {
  hilosAvailableLanguages,
  type HilosAvailableLanguage,
} from './availableLanguages.js'
import { hilosBrowserLanguages } from './browserLanguages.js'
import {
  hilosLanguageChoice,
  languageChoiceInForce,
  sendLanguageChoice,
  type HilosLanguageChoice,
} from './languageChoiceState.js'
import { resolveLanguageRow, suggestBrowserLanguages } from './languageMenu.js'
import { hilosTabLanguage, type HilosTabLanguage } from './tabLanguageState.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
} from '../state/signal.js'

/** The position the language window stands in: the short list, or every language with its regions. */
export type HilosLanguageWindowView = 'simple' | 'full'

/** Copy of the tab's language window, in English until the interface is translated. */
export const LANGUAGE_WINDOW_COPY = {
  simpleTitle: 'Language',
  fullTitle: 'Language and region',
  suggested: 'Suggested by your browser',
  allLanguages: 'All languages',
  toFull: 'Language and region…',
  toSimple: 'Simpler',
  close: 'Close',
  noRegion: 'No region',
  noRegions: 'No regions',
  defaultRegion: 'selected, default region',
  loading: 'Loading languages',
  refusalTitle: "Couldn't change language",
} as const

/** The language and the region the window marks; a null region marks the language alone. */
export interface HilosLanguageWindowMark {
  readonly languageId: number
  readonly localeId: number | null
}

/** One browser suggestion at the top of the window. */
export interface HilosLanguageWindowSuggestion {
  readonly languageId: number
  readonly languageCode: string
  readonly name: string
  readonly localeId: number | null
  readonly countryName: string | null
  readonly flag: string
  readonly marked: boolean
  /** What pressing the suggestion chooses: its language and its variant, if any. */
  readonly choice: HilosLanguageChoice
}

/** One region of a language; the country name is null for a locale without a country. */
export interface HilosLanguageWindowVariant {
  readonly localeId: number
  readonly localeCode: string
  readonly countryName: string | null
  readonly label: string
  readonly title: string
  readonly flag: string
  readonly pressed: boolean
  /** What pressing the variant chooses: its language and this region, "No region" too. */
  readonly choice: HilosLanguageChoice
}

/** One available language with its regions, in the order of the list. */
export interface HilosLanguageWindowLanguage {
  readonly languageId: number
  readonly languageCode: string
  readonly name: string
  readonly marked: boolean
  readonly markedCountryName: string | null
  readonly markedWithoutRegion: boolean
  readonly variants: readonly HilosLanguageWindowVariant[]
  /** What pressing the language in the simple view chooses: the language alone. */
  readonly choice: HilosLanguageChoice
}

/** What the window shows: the browser's suggestions and every available language. */
export interface HilosLanguageWindowContent {
  readonly suggestions: readonly HilosLanguageWindowSuggestion[]
  readonly languages: readonly HilosLanguageWindowLanguage[]
}

const windowView = createSignal<HilosLanguageWindowView | null>(null)
let opening = 0
let releaseSession: (() => void) | null = null

/**
 * The view the tab's one language window stands in, or null while it is
 * closed. The read side of the window's state, exported on its own so the
 * application shell, which mounts the window, reads it apart from the surfaces
 * that open it.
 */
export const hilosLanguageWindowView: ReadonlySignal<HilosLanguageWindowView | null> =
  windowView

/**
 * Open the window in its simple view - from any surface, the header menu's
 * "All languages…" among them. An open window returns to the simple view: the
 * view is a position of the window, and the last one is not remembered.
 */
export function openLanguageWindow(): void {
  if (windowView.get() === null) {
    opening++
  }
  windowView.set('simple')
}

/**
 * Move the open window to a view - "Language and region…" and "Simpler". A
 * closed window stays closed.
 *
 * @param view The view to stand in.
 */
export function showLanguageWindowView(view: HilosLanguageWindowView): void {
  if (windowView.get() === null) return
  windowView.set(view)
}

/** Close the window - Esc, the cross, "Close"; the view goes with it. */
export function closeLanguageWindow(): void {
  windowView.set(null)
}

/**
 * Close the window when the page turns: the tab leaves the page, another person
 * stands behind the session — a sign-in, a sign-out, a takeover starting or
 * stopping — or the session is replaced. A takeover strip changing its tone is
 * the same person and closes nothing.
 *
 * @returns The release for this binding of the page-turn counter.
 */
export function bindLanguageWindowSession(): () => void {
  releaseSession?.()
  const stopTurns = subscribeSignal(hilosPageTurn, closeLanguageWindow)
  const release = (): void => {
    if (releaseSession === release) {
      stopTurns()
      releaseSession = null
    }
  }
  releaseSession = release

  return release
}

/**
 * Submit a choice from the current opening. A refusal still reaches the
 * tracked action after that opening ends so it can notify the person who acted.
 *
 * @param choice The language and optional region to choose.
 * @param isMounted Whether the submitting component is still mounted.
 * @returns Null if the window cannot submit. Otherwise, track the handle and
 *   check `isCurrent()` when presenting inline feedback. A stale success
 *   resolves with an empty result. A success that closed the simple view
 *   belongs to that opening until the next one begins.
 */
export function chooseInLanguageWindow(
  choice: HilosLanguageChoice,
  isMounted: () => boolean = () => true,
): { readonly handle: ActionHandle; isCurrent(): boolean } | null {
  if (windowView.get() === null || hilosImpersonation.get() !== null) {
    return null
  }

  const submittedFrom = opening
  let closedOnSuccess = false
  const isCurrent = (): boolean => {
    const open = windowView.get() !== null
    return isMounted() && submittedFrom === opening && (open || closedOnSuccess)
  }
  const handle = sendLanguageChoice(choice, isCurrent)
  const done = handle.done.then((result) => {
    if (!isCurrent()) return {}
    if (windowView.get() === 'simple') {
      closedOnSuccess = true
      closeLanguageWindow()
    }
    return result
  })

  return { handle: { ...handle, done }, isCurrent }
}

/**
 * The mark shows the applied choice or the tab's language alone.
 *
 * @param choice The person's choice, or null when nothing was chosen.
 * @param tab The tab's active language and region, or null when it has none.
 * @returns The mark, or null when the tab has no language.
 */
export function languageWindowMark(
  choice: HilosLanguageChoice | null,
  tab: HilosTabLanguage | null,
): HilosLanguageWindowMark | null {
  if (tab === null) {
    return null
  }

  return (
    languageChoiceInForce(choice, tab) ?? {
      languageId: tab.languageId,
      localeId: null,
    }
  )
}

/**
 * One language of the list with its regions and what of it is marked.
 *
 * @param mark The marked language and region, or null when nothing is marked.
 * @param language The available language.
 */
function resolveWindowLanguage(
  mark: HilosLanguageWindowMark | null,
  language: HilosAvailableLanguage,
): HilosLanguageWindowLanguage {
  const marked = mark !== null && mark.languageId === language.id
  const markedLocaleId = marked ? mark.localeId : null

  const variants: HilosLanguageWindowVariant[] = language.locales.map(
    (locale) => {
      const { countryName, flag } = resolveLanguageRow(language, locale, false)
      const label = countryName ?? LANGUAGE_WINDOW_COPY.noRegion

      return {
        localeId: locale.id,
        localeCode: locale.code,
        countryName,
        label,
        title: `${label} · ${locale.code}`,
        flag,
        pressed: markedLocaleId === locale.id,
        choice: { languageId: language.id, localeId: locale.id },
      }
    },
  )
  const { languageCode, name, choice } = resolveLanguageRow(
    language,
    null,
    false,
  )

  return {
    languageId: language.id,
    languageCode,
    name,
    marked,
    markedCountryName:
      variants.find((variant) => variant.pressed)?.countryName ?? null,
    markedWithoutRegion: marked && markedLocaleId === null,
    variants,
    choice,
  }
}

/**
 * Resolve what the language window shows.
 *
 * The suggestions keep the current language, unlike the menu's. A suggestion
 * is marked only when the mark is exactly its variant; the languages keep the
 * order of the list. A mark on a language outside the list marks nothing.
 *
 * @param mark The marked language and region, or null when nothing is marked.
 * @param languages Available languages from the server, or null before loaded.
 * @param tags Browser language tags requested by the client.
 * @returns The window's content, or null while the languages are not loaded.
 */
export function resolveLanguageWindow(
  mark: HilosLanguageWindowMark | null,
  languages: readonly HilosAvailableLanguage[] | null,
  tags: readonly string[],
): HilosLanguageWindowContent | null {
  if (languages === null) {
    return null
  }

  const suggestions: HilosLanguageWindowSuggestion[] = suggestBrowserLanguages(
    tags,
    languages,
  ).map(({ language, locale }) => {
    const { languageCode, name, countryName, flag, choice } =
      resolveLanguageRow(language, locale, false)

    return {
      languageId: language.id,
      languageCode,
      name,
      localeId: locale?.id ?? null,
      countryName,
      flag,
      marked:
        mark !== null &&
        mark.languageId === choice.languageId &&
        mark.localeId === choice.localeId,
      choice,
    }
  })

  return {
    suggestions,
    languages: languages.map((language) =>
      resolveWindowLanguage(mark, language),
    ),
  }
}

/**
 * The language window's content for the current tab, or null before the list
 * of languages arrives. On a tab whose language its address names, a choice of
 * another language does not take effect and is not marked: the address's
 * language is marked, with no region, as when nothing was chosen.
 */
export const hilosLanguageWindowContent: ReadonlySignal<HilosLanguageWindowContent | null> =
  computedSignal(() => {
    const languages = hilosAvailableLanguages.languages.get()
    return resolveLanguageWindow(
      languageWindowMark(hilosLanguageChoice.get(), hilosTabLanguage.get()),
      languages,
      hilosBrowserLanguages.get(),
    )
  })
