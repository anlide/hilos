/// <reference types="node" />
// LanguageMenu-only transport inputs and the real boot binding used by its cases.
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import {
  ActionLifecycle,
  bindAvailableLanguagesScope,
  bindBrowserLanguages,
  bindImpersonation,
  bindLanguageChoiceState,
  bindPageTurn,
  bindSessionScope,
  bindSignOut,
  bindTabLanguageState,
  closeLanguageWindow,
  hilosAvailableLanguages,
  hilosToasts,
  PROTECTED_MODE_INACTIVE,
  RT_STALENESS_FRESH,
  ScopeManager,
  sessionUserId,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_LANGUAGES_STATE,
  type ActionLifecycleSource,
  type ConnectionState,
  type HilosAvailableLanguage,
  type HilosConnection,
  type HilosLanguageChoice,
  type HilosRouter,
  type HilosTabLanguage,
  type ProtectedModeStatus,
} from '@hilos/core/base'
import { vi } from 'vitest'
import type * as Vitest from 'vitest'

export type LanguageMenuRunner = Pick<
  typeof Vitest,
  'describe' | 'it' | 'expect'
>

export interface LanguageMenuInput {
  account?: boolean
  beforeMount?: (server: LanguageMenuServer) => void
  tabLanguage?: HilosTabLanguage | null
  languages?: readonly HilosAvailableLanguage[]
  browserLanguages?: readonly string[]
  shell?: boolean
}

/** The refusal the fake server sends for a language choice. */
export const LANGUAGE_CHOICE_REFUSAL = 'This language is not available.'

/** Raw frames do not flush a framework: stale events can follow in one turn. */
export interface LanguageMenuServer {
  readonly connection: HilosConnection
  readonly sendAction: ReturnType<
    typeof vi.fn<(action: string, data: unknown, requestId?: string) => boolean>
  >
  /**
   * A handshake answer. Who is signed in and the person's choice are restated
   * from the previous answer unless given; the person taking the session over
   * is named only when given.
   */
  handshake(
    tabLanguage: HilosTabLanguage | null,
    userId?: number | null,
    languageChoice?: HilosLanguageChoice | null,
    impersonatedById?: number,
  ): void
  /** The reply to the last action sent, or to the one the request id names. */
  reply(outcome: 'success' | 'fail', requestId?: string): void
  languages(list: readonly HilosAvailableLanguage[]): void
  browserLanguages(tags: readonly string[]): void
  impersonate(): void
  stopImpersonation(): void
  /** The tab leaves the page, as the navigator announces it. */
  leave(): void
  state(value: ConnectionState): void
  protectedMode(active: boolean): void
}

export interface LanguageMenuView {
  readonly root: HTMLElement
  readonly server: LanguageMenuServer
  update(change: () => void): Promise<void>
  keyboardFlush(): Promise<void>
  settle(): Promise<void>
  advance(milliseconds: number): Promise<void>
  unmount(): Promise<void>
}

export type WithLanguageMenu = (
  input: LanguageMenuInput,
  steps: (view: LanguageMenuView) => Promise<void>,
) => Promise<void>

const bootstrapCss = readFileSync(
  createRequire(import.meta.url).resolve('bootstrap/dist/css/bootstrap.css'),
  'utf8',
)

export const DEFAULT_TAB_LANGUAGE: HilosTabLanguage = {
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

export const GERMAN_TAB_LANGUAGE: HilosTabLanguage = {
  languageId: 3,
  languageCode: 'de',
  rtl: false,
  localeId: null,
  localeCode: null,
  formats: {
    date: 'DD.MM.YYYY',
    time: 'HH:mm:ss',
    number: '1.000,00',
    phone: '+49 30 123456',
    address: 'Street, City',
    measurement: 'metric',
    collation: 'und',
    firstWeekday: 1,
  },
}

export const DEFAULT_AVAILABLE_LANGUAGES: readonly HilosAvailableLanguage[] = [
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
      {
        id: 2,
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
      {
        id: 3,
        code: 'ru_UA',
        countryCode: 'ua',
        countryName: 'Ukraine',
      },
      {
        id: 4,
        code: 'ru_RU',
        countryCode: 'ru',
        countryName: 'Russia',
      },
    ],
  },
  {
    id: 3,
    code: 'de',
    nativeName: 'Deutsch',
    locales: [],
  },
]

export const DEFAULT_BROWSER_LANGUAGES: readonly string[] = [
  'ru-UA',
  'uk',
  'en-US',
  'de-CH',
]

export async function withLanguageMenuState(
  input: LanguageMenuInput,
  steps: (server: LanguageMenuServer) => Promise<void>,
): Promise<void> {
  const previousFocus = document.activeElement
  const stylesheet = document.head.appendChild(document.createElement('style'))
  stylesheet.textContent = bootstrapCss

  const listeners = new Map<string, Set<(payload: never) => void>>()
  const emit = (event: string, data: unknown): void => {
    for (const listener of listeners.get(event) ?? []) {
      listener(data as never)
    }
  }

  let state: ConnectionState = 'connected'
  let protectedModeStatus: ProtectedModeStatus = { ...PROTECTED_MODE_INACTIVE }

  const sendAction = vi.fn<
    (action: string, data: unknown, requestId?: string) => boolean
  >(() => true)
  const subscribeToGroup = vi.fn<(group: string) => boolean>(() => true)

  const connection = {
    get state() {
      return state
    },
    get protectedMode() {
      return protectedModeStatus
    },
    get rtStaleness() {
      return RT_STALENESS_FRESH
    },
    get reconnectDragging() {
      return false
    },
    get firstFrameHeld() {
      return false
    },
    sendAction,
    subscribeToGroup,
    on(event: string, listener: (payload: never) => void): () => void {
      const callbacks = listeners.get(event) ?? new Set()
      callbacks.add(listener)
      listeners.set(event, callbacks)

      return () => {
        callbacks.delete(listener)
      }
    },
  } as unknown as HilosConnection

  const scopes = new ScopeManager()
  let releaseSession: (() => void) | undefined
  let releaseImpersonation: (() => void) | undefined
  let releaseTabLanguage: (() => void) | undefined
  let releaseLanguageChoice: (() => void) | undefined
  let releaseBrowserLanguages: (() => void) | undefined
  let releaseTurns: (() => void) | undefined
  const leaves: Array<() => void> = []

  let currentBrowserLanguages: readonly string[] =
    input.browserLanguages ?? DEFAULT_BROWSER_LANGUAGES
  const navLanguagesDescriptor = Object.getOwnPropertyDescriptor(
    navigator,
    'languages',
  )
  Object.defineProperty(navigator, 'languages', {
    configurable: true,
    get: () => [...currentBrowserLanguages],
  })

  vi.useFakeTimers()
  hilosToasts.clear()

  try {
    const actions = new ActionLifecycle(
      connection as unknown as ActionLifecycleSource,
    )
    bindSessionScope(connection, scopes)
    // The page turns as the shell counts them, bound before the first answer:
    // the answers of this transport and a navigator that only announces leaves.
    releaseTurns = bindPageTurn(
      {
        onLeave(listener: () => void) {
          leaves.push(listener)
          return () => {}
        },
      } as unknown as HilosRouter,
      scopes,
      connection,
    )
    releaseSession = bindSignOut(scopes, actions)
    releaseImpersonation = bindImpersonation(scopes, actions)
    releaseTabLanguage = bindTabLanguageState(connection)
    releaseLanguageChoice = bindLanguageChoiceState(connection, actions)
    releaseBrowserLanguages = bindBrowserLanguages()

    bindAvailableLanguagesScope(
      connection,
      hilosAvailableLanguages,
      sessionUserId(scopes),
    )

    let currentUserId: number | null = input.account ? 1 : null
    let currentChoice: HilosLanguageChoice | null = null

    const server: LanguageMenuServer = {
      connection,
      sendAction,
      handshake(
        tabLanguage,
        userId = currentUserId,
        languageChoice = currentChoice,
        impersonatedById,
      ) {
        currentUserId = userId
        currentChoice = languageChoice
        emit('projectSignal', {
          type: SIGNAL_HANDSHAKE_RESPONSE,
          data: {
            entities: {
              currentUser: userId === null ? null : { id: userId, name: 'Ada' },
              ...(impersonatedById === undefined
                ? {}
                : {
                    impersonatedBy: { id: impersonatedById, name: 'Eve' },
                  }),
            },
            data: {
              tabLanguage,
              languageChoice,
            },
          },
        })
      },
      reply(outcome, requestId = sendAction.mock.lastCall?.[2]) {
        emit(outcome === 'success' ? 'actionSuccess' : 'actionError', {
          action: sendAction.mock.lastCall?.[0],
          requestId,
          reason: LANGUAGE_CHOICE_REFUSAL,
        })
      },
      languages(list) {
        emit('projectSignal', {
          type: SIGNAL_LANGUAGES_STATE,
          data: { languages: list },
        })
      },
      browserLanguages(tags) {
        currentBrowserLanguages = tags
        window.dispatchEvent(new Event('languagechange'))
      },
      impersonate() {
        scopes.session.data.set('impersonatedBy', { type: 'user', id: 9 })
      },
      stopImpersonation() {
        scopes.session.data.set('impersonatedBy', null)
      },
      leave() {
        for (const listener of leaves) listener()
      },
      state(value) {
        state = value
        emit('state', value)
      },
      protectedMode(active) {
        protectedModeStatus = {
          ...PROTECTED_MODE_INACTIVE,
          active,
          title: active ? 'Maintenance' : undefined,
        }
        emit('protectedMode', protectedModeStatus)
      },
    }

    const initialTabLanguage =
      input.tabLanguage === undefined ? DEFAULT_TAB_LANGUAGE : input.tabLanguage
    server.handshake(initialTabLanguage, currentUserId)
    server.languages(input.languages ?? DEFAULT_AVAILABLE_LANGUAGES)

    input.beforeMount?.(server)
    await steps(server)
  } finally {
    try {
      // Settle any abandoned action after the adapter has destroyed its surface.
      emit('state', 'disconnected')
      await Promise.resolve()
      await Promise.resolve()
      releaseTabLanguage?.()
      releaseLanguageChoice?.()
      releaseBrowserLanguages?.()
      releaseSession?.()
      releaseImpersonation?.()
      releaseTurns?.()
      hilosAvailableLanguages.clear()
      // The window's view is module state of the core: a case left open must not
      // open the next one.
      closeLanguageWindow()
      listeners.clear()
      hilosToasts.clear()
    } finally {
      stylesheet.remove()
      vi.restoreAllMocks()
      vi.unstubAllGlobals()
      if (navLanguagesDescriptor) {
        Object.defineProperty(navigator, 'languages', navLanguagesDescriptor)
      } else {
        Reflect.deleteProperty(navigator, 'languages')
      }
      vi.clearAllTimers()
      vi.useRealTimers()
      if (previousFocus instanceof HTMLElement && previousFocus.isConnected) {
        previousFocus.focus()
      }
    }
  }
}

export function byId(root: ParentNode, id: string): HTMLButtonElement {
  const target = root.querySelector<HTMLButtonElement>(`[data-id="${id}"]`)
  if (target === null) {
    throw new Error(`Missing LanguageMenu element: ${id}`)
  }

  return target
}

export function shown(element: HTMLElement | null): boolean {
  if (element === null || !element.isConnected) {
    return false
  }
  for (
    let node: HTMLElement | null = element;
    node;
    node = node.parentElement
  ) {
    const style = getComputedStyle(node)
    if (
      node.hidden ||
      style.display === 'none' ||
      style.visibility === 'hidden'
    ) {
      return false
    }
  }

  return true
}

export function key(element: Element, name: string): void {
  element.dispatchEvent(
    new KeyboardEvent('keydown', { key: name, bubbles: true }),
  )
}
