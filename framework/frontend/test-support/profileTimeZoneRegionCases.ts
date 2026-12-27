// Shared Your region cases for HilosProfileTimeZone across view frameworks.
import {
  ActionLifecycle,
  applyServerTime,
  bindAvailableLanguagesScope,
  bindImpersonation,
  bindLanguageChoiceState,
  bindSessionScope,
  bindSignOut,
  bindTabLanguageState,
  bindTimeZoneState,
  createHilosTimeZonePicker,
  DEFAULT_SPINNER_DELAY_MS,
  hilosAvailableLanguages,
  hilosOwnTimeZone,
  HilosPages,
  hilosToasts,
  ingest,
  ScopeManager,
  sessionUserId,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_LANGUAGES_STATE,
  type ActionLifecycleSource,
  type ConnectionState,
  type HilosAvailableLanguage,
  type HilosConnection,
  type HilosLanguageChoice,
  type HilosTabLanguage,
  type HilosTimeZonePicker,
} from '@hilos/core/base'
import { vi } from 'vitest'
import type * as Vitest from 'vitest'

import {
  DEFAULT_AVAILABLE_LANGUAGES,
  DEFAULT_TAB_LANGUAGE,
  GERMAN_TAB_LANGUAGE,
} from './languageMenuFixtures.js'
import { languagesWithoutLocaleCountry } from './profileLanguageFixtures.js'

export type ProfileTimeZoneRegionRunner = Pick<
  typeof Vitest,
  'describe' | 'it' | 'expect'
>

export interface ProfileTimeZoneCatalogEntry {
  readonly timeZone: string
  readonly countryCode?: string | null
}

export interface ProfileTimeZoneRegionInput {
  readonly ownTimeZone?: string | null
  readonly languageChoice?: HilosLanguageChoice | null
  readonly tabLanguage?: HilosTabLanguage | null
  readonly languages?: readonly HilosAvailableLanguage[] | null
  readonly catalog?: readonly ProfileTimeZoneCatalogEntry[]
}

export interface ProfileTimeZoneRegionServer {
  readonly picker: HilosTimeZonePicker
  readonly sendAction: ReturnType<
    typeof vi.fn<(action: string, data: unknown, requestId?: string) => boolean>
  >
  handshake(update?: {
    readonly ownTimeZone?: string | null
    readonly languageChoice?: HilosLanguageChoice | null
    readonly tabLanguage?: HilosTabLanguage | null
  }): void
  languages(list: readonly HilosAvailableLanguage[]): void
  clearLanguages(): void
  catalog(entries: readonly ProfileTimeZoneCatalogEntry[]): void
  reply(outcome: 'success' | 'fail', requestId?: string): void
}

export interface ProfileTimeZoneRegionView {
  readonly server: ProfileTimeZoneRegionServer
  open(): Promise<void>
  typeSearch(field: HTMLInputElement, value: string): Promise<void>
  update(change: () => void): Promise<void>
  settle(): Promise<void>
  advance(milliseconds: number): Promise<void>
}

export type WithProfileTimeZoneRegion = (
  input: ProfileTimeZoneRegionInput,
  steps: (view: ProfileTimeZoneRegionView) => Promise<void>,
) => Promise<void>

const DEFAULT_TIME_ZONE_CATALOG: readonly ProfileTimeZoneCatalogEntry[] = [
  { timeZone: 'UTC', countryCode: null },
  { timeZone: 'Europe/Warsaw', countryCode: 'PL' },
  { timeZone: 'Europe/London', countryCode: 'GB' },
  { timeZone: 'Europe/Kyiv', countryCode: 'UA' },
  { timeZone: 'Asia/Tokyo', countryCode: 'JP' },
  { timeZone: 'America/New_York', countryCode: 'US' },
  { timeZone: 'America/Los_Angeles', countryCode: 'US' },
]

const MANY_US_ZONES: readonly string[] = [
  'America/Adak',
  'America/Anchorage',
  'America/Boise',
  'America/Chicago',
  'America/Denver',
  'America/Detroit',
  'America/Indiana/Indianapolis',
  'America/Juneau',
  'America/Los_Angeles',
  'America/New_York',
  'America/Phoenix',
  'Pacific/Honolulu',
]

/**
 * Restore a nullable DOM attribute after a test mutates documentElement.
 *
 * @param element Element whose attribute should be restored.
 * @param name Attribute name.
 * @param value Previous attribute value, or null to remove it.
 */
function restoreAttribute(
  element: Element,
  name: string,
  value: string | null,
): void {
  if (value === null) {
    element.removeAttribute(name)
  } else {
    element.setAttribute(name, value)
  }
}

/**
 * Build a language choice referencing DEFAULT_AVAILABLE_LANGUAGES.
 *
 * @param languageCode Two-letter language code in the fixture catalog.
 * @param localeCode Variant code in that language, or null for language-only.
 */
function localeChoice(
  languageCode: string,
  localeCode: string | null,
): HilosLanguageChoice {
  const language = DEFAULT_AVAILABLE_LANGUAGES.find(
    (entry) => entry.code === languageCode,
  )
  if (language === undefined) {
    throw new Error(`Missing catalog language: ${languageCode}`)
  }
  if (localeCode === null) {
    return { languageId: language.id, localeId: null }
  }
  const locale = language.locales.find((entry) => entry.code === localeCode)
  if (locale === undefined) {
    throw new Error(`Missing catalog locale: ${localeCode}`)
  }

  return { languageId: language.id, localeId: locale.id }
}

/**
 * Build a tab language matching one entry of DEFAULT_AVAILABLE_LANGUAGES.
 *
 * @param languageCode Two-letter language code in the fixture catalog.
 * @param localeCode Variant code in that language, or null for language-only.
 */
function tabFor(
  languageCode: string,
  localeCode: string | null,
): HilosTabLanguage {
  const language = DEFAULT_AVAILABLE_LANGUAGES.find(
    (entry) => entry.code === languageCode,
  )
  if (language === undefined) {
    throw new Error(`Missing catalog language: ${languageCode}`)
  }
  if (localeCode === null) {
    return {
      ...DEFAULT_TAB_LANGUAGE,
      languageId: language.id,
      languageCode: language.code,
      localeId: null,
      localeCode: null,
    }
  }
  const locale = language.locales.find((entry) => entry.code === localeCode)
  if (locale === undefined) {
    throw new Error(`Missing catalog locale: ${localeCode}`)
  }

  return {
    ...DEFAULT_TAB_LANGUAGE,
    languageId: language.id,
    languageCode: language.code,
    localeId: locale.id,
    localeCode: locale.code,
  }
}

/**
 * Own the fake transport, language/time-zone bindings, picker and full cleanup
 * around one mounted view framework adapter.
 *
 * @param input Initial time zone, language choice, tab language and catalog.
 * @param steps Adapter mount, scenario steps and adapter unmount.
 */
export async function withProfileTimeZoneRegionState(
  input: ProfileTimeZoneRegionInput,
  steps: (server: ProfileTimeZoneRegionServer) => Promise<void>,
): Promise<void> {
  const previousLang = document.documentElement.getAttribute('lang')
  const previousDir = document.documentElement.getAttribute('dir')

  vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] })
  vi.setSystemTime(new Date('2026-01-01T00:00:10Z'))
  applyServerTime(Date.now())
  const resolved = new Intl.DateTimeFormat().resolvedOptions()
  vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockImplementation(
    () => ({ ...resolved, timeZone: 'Europe/Warsaw' }),
  )

  const listeners = new Map<string, Set<(payload: never) => void>>()
  const emit = (event: string, payload: unknown): void => {
    for (const listener of listeners.get(event) ?? []) {
      listener(payload as never)
    }
  }
  const sendAction = vi.fn<
    (action: string, data: unknown, requestId?: string) => boolean
  >(() => true)
  const source = {
    projectTimeZone: 'Asia/Kathmandu',
    get state(): ConnectionState {
      return 'connected'
    },
    sendAction,
    subscribeToGroup: () => true,
    on(event: string, listener: (payload: never) => void): () => void {
      const callbacks = listeners.get(event) ?? new Set()
      callbacks.add(listener)
      listeners.set(event, callbacks)

      return () => callbacks.delete(listener)
    },
  }
  const connection = source as unknown as HilosConnection
  const actions = new ActionLifecycle(source as ActionLifecycleSource)
  const scopes = new ScopeManager()
  bindSessionScope(connection, scopes)
  const stopSignOut = bindSignOut(scopes, actions)
  const stopImpersonation = bindImpersonation(scopes, actions)
  const stopTimeZone = bindTimeZoneState(connection)
  const stopChoice = bindLanguageChoiceState(connection, actions)
  const stopTabLanguage = bindTabLanguageState(connection)
  hilosAvailableLanguages.clear()
  bindAvailableLanguagesScope(
    connection,
    hilosAvailableLanguages,
    sessionUserId(scopes),
  )

  const page = scopes.openPage(HilosPages.PROFILE)
  let currentOwnTimeZone: string | null =
    input.ownTimeZone === undefined ? 'Asia/Tokyo' : input.ownTimeZone
  let currentChoice: HilosLanguageChoice | null =
    input.languageChoice === undefined ? null : input.languageChoice
  let currentTabLanguage: HilosTabLanguage | null =
    input.tabLanguage === undefined ? DEFAULT_TAB_LANGUAGE : input.tabLanguage

  const picker = createHilosTimeZonePicker({ connection, actions, scopes })

  const server: ProfileTimeZoneRegionServer = {
    picker,
    sendAction,
    handshake(update = {}) {
      if ('ownTimeZone' in update) {
        currentOwnTimeZone = update.ownTimeZone ?? null
      }
      if ('languageChoice' in update) {
        currentChoice = update.languageChoice ?? null
      }
      if ('tabLanguage' in update) {
        currentTabLanguage = update.tabLanguage ?? null
      }
      emit('projectSignal', {
        type: SIGNAL_HANDSHAKE_RESPONSE,
        data: {
          entities: {
            currentUser: { id: 1, timeZone: currentOwnTimeZone },
          },
          data: {
            languageChoice: currentChoice,
            tabLanguage: currentTabLanguage,
          },
        },
      })
    },
    languages(list) {
      emit('projectSignal', {
        type: SIGNAL_LANGUAGES_STATE,
        data: { languages: list },
      })
    },
    clearLanguages() {
      hilosAvailableLanguages.clear()
    },
    catalog(entries) {
      ingest(page, {
        lists: {
          profileTimeZones: {
            cleared: true,
            items: entries.map(({ timeZone, countryCode }) => ({
              itemKey: timeZone,
              slots:
                countryCode === undefined
                  ? { timeZone }
                  : { timeZone, countryCode },
            })),
          },
        },
      })
    },
    reply(outcome, requestId = sendAction.mock.lastCall?.[2]) {
      emit(outcome === 'success' ? 'actionSuccess' : 'actionError', {
        action: 'hilos_time_zone_pick',
        requestId,
        reason: 'This time zone is no longer available.',
      })
    },
  }

  try {
    server.catalog(input.catalog ?? DEFAULT_TIME_ZONE_CATALOG)
    server.handshake()
    if (input.languages !== null) {
      server.languages(input.languages ?? DEFAULT_AVAILABLE_LANGUAGES)
    }
    await steps(server)
  } finally {
    try {
      picker.dispose()
      emit('state', 'disconnected')
      await Promise.resolve()
      await Promise.resolve()
      stopChoice()
      stopTabLanguage()
      stopTimeZone()
      stopImpersonation()
      stopSignOut()
      // Release leaves the last answer readable. Rebinding clears it.
      bindLanguageChoiceState(connection, actions)()
      bindTabLanguageState(connection)()
      hilosAvailableLanguages.clear()
      hilosToasts.clear()
      listeners.clear()
    } finally {
      restoreAttribute(document.documentElement, 'lang', previousLang)
      restoreAttribute(document.documentElement, 'dir', previousDir)
      document.body.innerHTML = ''
      document.body.classList.remove('modal-open')
      vi.clearAllTimers()
      vi.useRealTimers()
      vi.restoreAllMocks()
      vi.unstubAllGlobals()
      bindTimeZoneState({ on: () => () => {} } as unknown as HilosConnection)()
      applyServerTime(Date.now())
    }
  }
}

function modal(): HTMLElement | null {
  return document.querySelector<HTMLElement>(
    '[data-id="profile-time-zone-modal"]',
  )
}

function dialog(): HTMLElement | null {
  return modal()?.closest<HTMLElement>('[role="dialog"]') ?? null
}

function openDialog(): HTMLElement {
  const found = dialog()
  if (found === null) {
    throw new Error('Missing time zone dialog')
  }

  return found
}

function byId<T extends HTMLElement = HTMLButtonElement>(id: string): T {
  const found = openDialog().querySelector<T>(`[data-id="${id}"]`)
  if (found === null) {
    throw new Error(`Missing ${id}`)
  }

  return found
}

function searchInput(): HTMLInputElement {
  return byId<HTMLInputElement>('profile-time-zone-search')
}

function automaticButton(): HTMLButtonElement {
  return byId('profile-time-zone-automatic')
}

function regionOption(timeZone: string): HTMLButtonElement {
  return byId(`profile-time-zone-region-option-${timeZone}`)
}

function allOption(timeZone: string): HTMLButtonElement {
  return byId(`profile-time-zone-option-${timeZone}`)
}

function headings(): string[] {
  return Array.from(
    openDialog().querySelectorAll('h6'),
    (heading) => heading.textContent?.trim() ?? '',
  )
}

function regionButtons(): HTMLButtonElement[] {
  return Array.from(
    openDialog().querySelectorAll<HTMLButtonElement>(
      '[data-id^="profile-time-zone-region-option-"]',
    ),
  )
}

function allOptionButtons(): HTMLButtonElement[] {
  return Array.from(
    openDialog().querySelectorAll<HTMLButtonElement>(
      '[data-id^="profile-time-zone-option-"]',
    ),
  )
}

function modalOptionIds(): string[] {
  return Array.from(
    byId<HTMLElement>('profile-time-zone-modal').querySelectorAll('button'),
    (button) => button.getAttribute('data-id') ?? '',
  )
}

/**
 * Register the shared Your region time-zone picker cases against a view SDK.
 *
 * @param sdk View framework label shown in Vitest output.
 * @param runner The local Vitest describe/it/expect hooks.
 * @param withProfileTimeZoneRegion Adapter wrapping withProfileTimeZoneRegionState.
 */
export function registerProfileTimeZoneRegionCases(
  sdk: string,
  runner: ProfileTimeZoneRegionRunner,
  withProfileTimeZoneRegion: WithProfileTimeZoneRegion,
): void {
  const { describe, it, expect } = runner

  describe(`Time zone Your region group on ${sdk}`, () => {
    it('renders Your region between Automatic and All time zones while keeping the zones in the full list', async () => {
      await withProfileTimeZoneRegion(
        {
          ownTimeZone: 'Asia/Tokyo',
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: tabFor('en', 'en_GB'),
        },
        async (view) => {
          await view.open()

          expect(headings()).toEqual([
            'Your region · United Kingdom',
            'All time zones',
          ])
          expect(modalOptionIds()).toEqual([
            'profile-time-zone-automatic',
            'profile-time-zone-region-option-Europe/London',
            'profile-time-zone-option-America/Los_Angeles',
            'profile-time-zone-option-America/New_York',
            'profile-time-zone-option-Asia/Tokyo',
            'profile-time-zone-option-Europe/Kyiv',
            'profile-time-zone-option-Europe/London',
            'profile-time-zone-option-Europe/Warsaw',
            'profile-time-zone-option-UTC',
          ])
          const headingNodes = openDialog().querySelectorAll('h6')
          expect(
            automaticButton().compareDocumentPosition(headingNodes[0]!) &
              Node.DOCUMENT_POSITION_FOLLOWING,
          ).toBeTruthy()
          expect(
            headingNodes[0]!.compareDocumentPosition(
              regionOption('Europe/London'),
            ) & Node.DOCUMENT_POSITION_FOLLOWING,
          ).toBeTruthy()
          expect(
            regionOption('Europe/London').compareDocumentPosition(
              headingNodes[1]!,
            ) & Node.DOCUMENT_POSITION_FOLLOWING,
          ).toBeTruthy()
          expect(
            headingNodes[1]!.compareDocumentPosition(
              allOption('Europe/London'),
            ) & Node.DOCUMENT_POSITION_FOLLOWING,
          ).toBeTruthy()

          expect(regionOption('Europe/London').textContent).toContain(
            'Europe/London',
          )
          expect(regionOption('Europe/London').textContent).toContain('00:00')
          expect(allOption('Europe/London').textContent).toContain('00:00')
          expect(view.server.sendAction).not.toHaveBeenCalled()
          expect(hilosOwnTimeZone.get()).toBe('Asia/Tokyo')
        },
      )
    })

    it('renders every zone of a multi-zone country without truncation or nested scroll styles', async () => {
      await withProfileTimeZoneRegion(
        {
          ownTimeZone: 'Asia/Tokyo',
          languageChoice: localeChoice('en', 'en_US'),
          tabLanguage: tabFor('en', 'en_US'),
          catalog: [
            { timeZone: 'UTC', countryCode: null },
            ...MANY_US_ZONES.map((timeZone) => ({
              timeZone,
              countryCode: 'US',
            })),
          ],
        },
        async (view) => {
          await view.open()

          expect(headings()).toEqual([
            'Your region · United States',
            'All time zones',
          ])
          expect(
            regionButtons().map((button) => button.getAttribute('data-id')),
          ).toEqual(
            MANY_US_ZONES.map(
              (zone) => `profile-time-zone-region-option-${zone}`,
            ),
          )
          expect(
            allOptionButtons().map((button) => button.getAttribute('data-id')),
          ).toEqual(
            [...MANY_US_ZONES, 'Asia/Tokyo', 'UTC']
              .sort()
              .map((zone) => `profile-time-zone-option-${zone}`),
          )
          expect(
            byId<HTMLElement>('profile-time-zone-modal').querySelector(
              '[style]',
            ),
          ).toBeNull()
        },
      )
    })

    it.each([
      {
        label: 'an automatic tab language without an explicit choice',
        input: {
          languageChoice: null,
          tabLanguage: DEFAULT_TAB_LANGUAGE,
        },
      },
      {
        label: 'a language choice without a region',
        input: {
          languageChoice: localeChoice('en', null),
          tabLanguage: tabFor('en', null),
        },
      },
      {
        label: 'a stored choice inactive on another language tab',
        input: {
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: GERMAN_TAB_LANGUAGE,
        },
      },
      {
        label: 'a chosen locale without a country',
        input: {
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: DEFAULT_TAB_LANGUAGE,
          languages: languagesWithoutLocaleCountry('en_GB'),
        },
      },
      {
        label: 'disabled I18N (null tab language)',
        input: {
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: null,
        },
      },
      {
        label: 'an unavailable language list',
        input: {
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: DEFAULT_TAB_LANGUAGE,
          languages: null,
        },
      },
      {
        label: 'a country with no zones in the server catalog',
        input: {
          languageChoice: localeChoice('ru', 'ru_RU'),
          tabLanguage: tabFor('ru', 'ru_RU'),
        },
      },
    ])('omits Your region for $label', async ({ input }) => {
      await withProfileTimeZoneRegion(input, async (view) => {
        await view.open()

        expect(headings()).toEqual(['All time zones'])
        expect(openDialog().textContent).not.toContain('Your region')
        expect(regionButtons()).toHaveLength(0)
        expect(automaticButton()).toBeDefined()
        expect(allOption('Europe/London')).toBeDefined()
      })
    })

    it('marks a selected country zone with aria-current in both Your region and All time zones', async () => {
      await withProfileTimeZoneRegion(
        {
          ownTimeZone: 'Europe/London',
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: tabFor('en', 'en_GB'),
        },
        async (view) => {
          await view.open()

          expect(
            regionOption('Europe/London').getAttribute('aria-current'),
          ).toBe('true')
          expect(allOption('Europe/London').getAttribute('aria-current')).toBe(
            'true',
          )
          expect(
            regionOption('Europe/London')
              .querySelector('i')
              ?.getAttribute('aria-hidden'),
          ).toBe('true')
          expect(
            allOption('Europe/London')
              .querySelector('i')
              ?.getAttribute('aria-hidden'),
          ).toBe('true')
          expect(automaticButton().hasAttribute('aria-current')).toBe(false)
          expect(allOption('Asia/Tokyo').hasAttribute('aria-current')).toBe(
            false,
          )

          await view.update(() =>
            view.server.handshake({ ownTimeZone: 'Asia/Tokyo' }),
          )
          expect(
            regionOption('Europe/London').hasAttribute('aria-current'),
          ).toBe(false)
          expect(allOption('Europe/London').hasAttribute('aria-current')).toBe(
            false,
          )
          expect(allOption('Asia/Tokyo').getAttribute('aria-current')).toBe(
            'true',
          )

          await view.update(() =>
            view.server.handshake({ ownTimeZone: 'Europe/London' }),
          )
          expect(
            regionOption('Europe/London').getAttribute('aria-current'),
          ).toBe('true')
          expect(allOption('Europe/London').getAttribute('aria-current')).toBe(
            'true',
          )
        },
      )
    })

    it('binds aria-busy and one deferred spinner strictly to the pressed button across duplicate zones', async () => {
      await withProfileTimeZoneRegion(
        {
          ownTimeZone: 'Asia/Tokyo',
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: tabFor('en', 'en_GB'),
        },
        async (view) => {
          await view.open()

          const fromAll = allOption('Europe/London')
          const fromRegion = regionOption('Europe/London')

          await view.update(() => fromAll.click())
          expect(view.server.sendAction).toHaveBeenCalledExactlyOnceWith(
            'hilos_time_zone_pick',
            { timeZone: 'Europe/London' },
            '1',
          )
          expect(fromAll.getAttribute('aria-busy')).toBe('true')
          expect(fromRegion.hasAttribute('aria-busy')).toBe(false)
          expect(fromAll.disabled).toBe(true)
          expect(fromRegion.disabled).toBe(true)
          await view.advance(DEFAULT_SPINNER_DELAY_MS)
          expect(
            openDialog().querySelectorAll(
              '[data-id="profile-time-zone-loading"]',
            ),
          ).toHaveLength(1)
          expect(fromAll.contains(byId('profile-time-zone-loading'))).toBe(true)
          expect(fromRegion.contains(byId('profile-time-zone-loading'))).toBe(
            false,
          )

          await view.update(() => view.server.reply('fail'))
          await view.settle()
          expect(dialog()).not.toBeNull()
          expect(
            openDialog().querySelector('[data-id="profile-time-zone-loading"]'),
          ).toBeNull()
          expect(fromAll.hasAttribute('aria-busy')).toBe(false)
          expect(fromRegion.disabled).toBe(false)

          await view.update(() => fromRegion.click())
          expect(view.server.sendAction).toHaveBeenCalledTimes(2)
          expect(view.server.sendAction).toHaveBeenLastCalledWith(
            'hilos_time_zone_pick',
            { timeZone: 'Europe/London' },
            '2',
          )
          expect(hilosOwnTimeZone.get()).toBe('Asia/Tokyo')
          expect(fromRegion.getAttribute('aria-busy')).toBe('true')
          expect(fromAll.hasAttribute('aria-busy')).toBe(false)

          await view.advance(DEFAULT_SPINNER_DELAY_MS - 1)
          expect(
            openDialog().querySelector('[data-id="profile-time-zone-loading"]'),
          ).toBeNull()

          await view.advance(1)
          const spinners = openDialog().querySelectorAll(
            '[data-id="profile-time-zone-loading"]',
          )
          expect(spinners).toHaveLength(1)
          const spinner = byId('profile-time-zone-loading')
          expect(spinner.getAttribute('role')).toBe('status')
          expect(spinner.textContent?.trim()).toBe('Loading…')
          expect(fromRegion.contains(spinner)).toBe(true)
          expect(fromAll.contains(spinner)).toBe(false)

          await view.update(() => {
            view.server.handshake({ ownTimeZone: 'Europe/London' })
            view.server.reply('success')
          })
          await view.settle()
          expect(dialog()).toBeNull()
          expect(hilosOwnTimeZone.get()).toBe('Europe/London')
        },
      )
    })

    it('hides Automatic and Your region during search and restores them when cleared', async () => {
      await withProfileTimeZoneRegion(
        {
          ownTimeZone: 'Asia/Tokyo',
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: tabFor('en', 'en_GB'),
        },
        async (view) => {
          await view.open()

          expect(headings()).toEqual([
            'Your region · United Kingdom',
            'All time zones',
          ])
          expect(regionButtons()).toHaveLength(1)

          await view.typeSearch(searchInput(), 'london')
          expect(headings()).toEqual(['Found'])
          expect(openDialog().textContent).not.toContain('Your region')
          expect(
            openDialog().querySelector(
              '[data-id="profile-time-zone-automatic"]',
            ),
          ).toBeNull()
          expect(regionButtons()).toHaveLength(0)
          expect(
            allOptionButtons().map((button) => button.getAttribute('data-id')),
          ).toEqual(['profile-time-zone-option-Europe/London'])

          await view.typeSearch(searchInput(), 'no such city')
          expect(headings()).toEqual(['Found'])
          expect(regionButtons()).toHaveLength(0)
          expect(byId('profile-time-zone-empty').textContent?.trim()).toBe(
            'No time zones match',
          )

          await view.typeSearch(searchInput(), ' _ ')
          expect(headings()).toEqual([
            'Your region · United Kingdom',
            'All time zones',
          ])
          expect(automaticButton()).toBeDefined()
          expect(regionOption('Europe/London')).toBeDefined()

          await view.typeSearch(searchInput(), '')
          expect(headings()).toEqual([
            'Your region · United Kingdom',
            'All time zones',
          ])
          expect(regionButtons()).toHaveLength(1)
          expect(allOption('Europe/London')).toBeDefined()
          expect(
            openDialog().querySelector('[data-id="profile-time-zone-empty"]'),
          ).toBeNull()
          expect(view.server.sendAction).not.toHaveBeenCalled()
        },
      )
    })

    it('updates and removes Your region live when the chosen country changes from another device', async () => {
      await withProfileTimeZoneRegion(
        {
          ownTimeZone: 'America/New_York',
          languageChoice: localeChoice('en', 'en_GB'),
          tabLanguage: tabFor('en', 'en_GB'),
        },
        async (view) => {
          await view.open()

          const initialDialog = openDialog()
          const initialInput = searchInput()
          expect(headings()).toEqual([
            'Your region · United Kingdom',
            'All time zones',
          ])
          expect(
            regionButtons().map((button) => button.getAttribute('data-id')),
          ).toEqual(['profile-time-zone-region-option-Europe/London'])

          await view.update(() =>
            view.server.handshake({
              languageChoice: localeChoice('en', 'en_US'),
              tabLanguage: tabFor('en', 'en_US'),
            }),
          )
          expect(openDialog()).toBe(initialDialog)
          expect(searchInput()).toBe(initialInput)
          expect(headings()).toEqual([
            'Your region · United States',
            'All time zones',
          ])
          expect(
            regionButtons().map((button) => button.getAttribute('data-id')),
          ).toEqual([
            'profile-time-zone-region-option-America/Los_Angeles',
            'profile-time-zone-region-option-America/New_York',
          ])
          expect(
            regionOption('America/New_York').getAttribute('aria-current'),
          ).toBe('true')
          expect(
            allOption('America/New_York').getAttribute('aria-current'),
          ).toBe('true')
          expect(allOption('Europe/London')).toBeDefined()

          await view.update(() =>
            view.server.handshake({ languageChoice: null }),
          )
          expect(openDialog()).toBe(initialDialog)
          expect(headings()).toEqual(['All time zones'])
          expect(openDialog().textContent).not.toContain('Your region')
          expect(regionButtons()).toHaveLength(0)
          expect(automaticButton()).toBeDefined()
          expect(allOption('America/New_York')).toBeDefined()

          await view.update(() =>
            view.server.handshake({
              languageChoice: localeChoice('ru', 'ru_UA'),
              tabLanguage: tabFor('ru', 'ru_UA'),
            }),
          )
          expect(openDialog()).toBe(initialDialog)
          expect(headings()).toEqual([
            'Your region · Ukraine',
            'All time zones',
          ])
          expect(
            regionButtons().map((button) => button.getAttribute('data-id')),
          ).toEqual(['profile-time-zone-region-option-Europe/Kyiv'])
          expect(view.server.sendAction).not.toHaveBeenCalled()
        },
      )
    })
  })
}
