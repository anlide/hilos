// The shared bench of the Angular language and country pages and windows: a
// real action lifecycle, a real scope manager and the SDK's own table binder
// over a connection whose delivery alone is replaced, so a test speaks in the
// frames the server would send — the languages, countries, names or locales
// table by the page. A test mounts a component into TestBed through it, reads
// the DOM by data-id, and drives the window with native events. A country tab
// can also stand where an app puts it: in the routed outlet over the real
// navigator and page subscription (liveCountryTab).
import { NgComponentOutlet } from '@angular/common'
import { Component } from '@angular/core'
import type { Provider, Type } from '@angular/core'
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  ActionLifecycle,
  HilosPages,
  PageSubscription,
  ScopeManager,
  bindAdminAccess,
  createAppPageRouter,
  createHilosRouter,
  createSignal,
  hilosToasts,
  pageIdentity,
} from '@hilos/core/base'
import { COUNTRY_CARD_DATA } from '@hilos/core/admin/i18n'
import type {
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
  PageSubscriptionError,
  Scope,
} from '@hilos/core/base'
import type {
  HilosI18nCountryCard,
  HilosI18nCountryRow,
  HilosI18nLanguageCard,
  HilosI18nLanguageContext,
  HilosI18nLanguageRow,
  HilosI18nLocaleFormats,
  HilosI18nLocaleRow,
  HilosI18nLocaleTemplates,
  HilosI18nNameRow,
} from '@hilos/core/admin/i18n'
import { createTableWindowServer } from '@hilos/core/testing'
import { afterEach, vi } from 'vitest'

import { HilosView } from '../../src/HilosView.js'
import { HILOS_ROUTER } from '../../src/hilosRouterToken.js'

/** A switched-off language from the built-in catalog, free to delete. */
export const language: HilosI18nLanguageRow = {
  languageId: 19,
  rowKey: '19',
  code: 'uk',
  nativeName: 'Українська',
  rtl: false,
  enabled: false,
  isDefault: false,
  isOwn: false,
  canDelete: true,
  deleteReason: null,
  deleteDisabledReason:
    'The server has not cleared this language for deletion.',
}

/** The main card of {@link language}. */
export const languageCard: HilosI18nLanguageCard = {
  languageId: 19,
  code: 'uk',
  nativeName: 'Українська',
  rtl: false,
  enabled: false,
  summary: {
    isDefault: false,
    isOwn: false,
    localeCount: 2,
    enabledLocaleCount: 0,
    nameCount: 3,
    countrylessLocale: 'missing',
    canDelete: true,
    deleteReason: null,
  },
}

/** The English name for Ukrainian has a base form and three corrections. */
export const englishName: HilosI18nNameRow = {
  inLanguageId: 11,
  nameId: 301,
  rowKey: '11',
  code: 'en',
  nativeName: 'English',
  name: 'Ukrainian',
  corrections: [
    {
      localeId: 501,
      nameId: 401,
      countryId: 101,
      localeCode: 'en-GB',
      countryCode: 'gb',
      countryName: 'United Kingdom',
      name: 'Ukrainian (UK)',
    },
    {
      localeId: 502,
      nameId: 402,
      countryId: 102,
      localeCode: 'en-US',
      countryCode: 'us',
      countryName: null,
      name: '',
    },
    {
      localeId: 503,
      nameId: null,
      countryId: 103,
      localeCode: 'en-CA',
      countryCode: 'ca',
      countryName: 'Canada',
      name: null,
    },
  ],
}

/** A stored empty name in Spanish, with nothing under it. */
export const spanishName: HilosI18nNameRow = {
  inLanguageId: 15,
  nameId: 301,
  rowKey: '15',
  code: 'es',
  nativeName: 'Español',
  name: '',
  corrections: [],
}

/** No name in French at all. */
export const frenchName: HilosI18nNameRow = {
  inLanguageId: 13,
  nameId: null,
  rowKey: '13',
  code: 'fr',
  nativeName: 'Français',
  name: null,
  corrections: [],
}

/** The formats of the built-in catalog for uk-UA. */
export const catalogFormats: HilosI18nLocaleFormats = {
  date: 'dd.MM.yyyy',
  time: 'HH:mm',
  number: '1 234,5',
  phone: '+380 XX XXX XX XX',
  address: 'street, city, postcode',
  measurement: 'metric',
  collation: 'uk',
  firstWeekday: 1,
}

/** The closed format lists the first page answer carries. */
export const localeTemplates: HilosI18nLocaleTemplates = {
  date: ['dd.MM.yyyy', 'yyyy-MM-dd'],
  time: ['HH:mm', 'h:mm a'],
  number: ['1 234,5', '1,234.5'],
  phone: ['+380 XX XXX XX XX', '+1 XXX XXX XXXX'],
  address: ['street, city, postcode', 'city, street'],
  measurement: ['metric', 'imperial'],
  collation: ['uk', 'en'],
  firstWeekday: [1, 2, 3, 4, 5, 6, 0],
}

/** The language's own pair: a switched-on locale without a country. */
export const countrylessLocale: HilosI18nLocaleRow = {
  languageId: 19,
  countryId: null,
  localeId: 19000,
  rowKey: '19:null',
  countryCode: null,
  countryName: null,
  localeCode: 'uk',
  enabled: true,
  isCountryDefault: false,
  formats: catalogFormats,
  catalogFormats,
}

/** A switched-off locale of a country the catalog knows. */
export const ukraineLocale: HilosI18nLocaleRow = {
  languageId: 19,
  countryId: 108,
  localeId: 19108,
  rowKey: '19:108',
  countryCode: 'ua',
  countryName: 'Україна',
  localeCode: 'uk-UA',
  enabled: false,
  isCountryDefault: false,
  formats: catalogFormats,
  catalogFormats,
}

/** A pair without a locale that the catalog does not know. */
export const polandPair: HilosI18nLocaleRow = {
  languageId: 19,
  countryId: 146,
  localeId: null,
  rowKey: '19:146',
  countryCode: 'pl',
  countryName: null,
  localeCode: null,
  enabled: null,
  isCountryDefault: false,
  formats: null,
  catalogFormats: null,
}

/** A switched-off country from the built-in catalog, kept by its own locale. */
export const country: HilosI18nCountryRow = {
  countryId: 102,
  rowKey: '102',
  code: 'us',
  name: 'United States',
  currencySymbol: '$',
  currencyCode: 'USD',
  defaultLocaleId: null,
  defaultLocaleCode: null,
  enabled: false,
  isOwn: false,
  locales: [
    { localeId: 11102, code: 'en-US', enabled: true },
    { localeId: 15102, code: 'es-US', enabled: false },
  ],
  catalogDefaultLocaleCode: 'en-US',
  canDelete: false,
  deleteReason: 'known',
  deleteDisabledReason: 'The server does not allow this country to be deleted.',
}

/** The main card of {@link country}. */
export const countryCard: HilosI18nCountryCard = {
  countryId: 102,
  code: 'us',
  currencySymbol: '$',
  currencyCode: 'USD',
  enabled: false,
  summary: {
    name: 'United States',
    isOwn: false,
    defaultLocaleId: null,
    defaultLocaleCode: null,
    defaultLocale: 'missing',
    localeCount: 2,
    nameCount: 3,
    locales: [
      { localeId: 11102, code: 'en-US', enabled: true },
      { localeId: 15102, code: 'es-US', enabled: false },
    ],
    catalogDefaultLocaleCode: 'en-US',
    canDelete: false,
    deleteReason: 'known',
  },
}

/** How United States is written in English: a base with three corrections. */
export const usInEnglish: HilosI18nNameRow = {
  inLanguageId: 11,
  nameId: 301,
  rowKey: '11',
  code: 'en',
  nativeName: 'English',
  name: 'United States',
  corrections: [
    {
      localeId: 501,
      nameId: 401,
      countryId: 101,
      localeCode: 'en-GB',
      countryCode: 'gb',
      countryName: 'United Kingdom',
      name: 'USA',
    },
    {
      localeId: 502,
      nameId: 402,
      countryId: 102,
      localeCode: 'en-US',
      countryCode: 'us',
      countryName: null,
      name: '',
    },
    {
      localeId: 503,
      nameId: null,
      countryId: 103,
      localeCode: 'en-CA',
      countryCode: 'ca',
      countryName: 'Canada',
      name: null,
    },
  ],
}

/** A stored empty name of United States in Spanish, with nothing under it. */
export const usInSpanish: HilosI18nNameRow = {
  inLanguageId: 15,
  nameId: 301,
  rowKey: '15',
  code: 'es',
  nativeName: 'Español',
  name: '',
  corrections: [],
}

/** No name of United States in French at all. */
export const usInFrench: HilosI18nNameRow = {
  inLanguageId: 13,
  nameId: null,
  rowKey: '13',
  code: 'fr',
  nativeName: 'Français',
  name: null,
  corrections: [],
}

/** A row of any table a bench page binds. */
type BenchRow =
  | HilosI18nLanguageRow
  | HilosI18nCountryRow
  | HilosI18nNameRow
  | HilosI18nLocaleRow

/** The table a bench page binds: its key and the slot a row rides under. */
const BENCH_TABLES: Record<string, { tableKey: string; slot: string }> = {
  [HilosPages.I18N_LANGUAGE_NAMES]: {
    tableKey: 'hilosI18nLanguageNames',
    slot: 'language',
  },
  [HilosPages.I18N_LANGUAGE_LOCALES]: {
    tableKey: 'hilosI18nLanguageLocales',
    slot: 'locale',
  },
  [HilosPages.I18N_COUNTRIES]: {
    tableKey: 'hilosI18nCountries',
    slot: 'country',
  },
  [HilosPages.I18N_COUNTRY_NAMES]: {
    tableKey: 'hilosI18nCountryNames',
    slot: 'language',
  },
}

/** The pages of the bench that stand on one country. */
const COUNTRY_PAGES: readonly string[] = [
  HilosPages.I18N_COUNTRY,
  HilosPages.I18N_COUNTRY_NAMES,
]

/** The language's three tabs, which share one entity head. */
const LANGUAGE_PAGES: readonly string[] = [
  HilosPages.I18N_LANGUAGE,
  HilosPages.I18N_LANGUAGE_NAMES,
  HilosPages.I18N_LANGUAGE_LOCALES,
]

/** The country's catalog lead: the owner's, and the main tab's own. */
const COUNTRY_OWNER_LEAD =
  'A single country: currency, default locale, and state.'

/** Each country tab's own catalog label and lead. */
const COUNTRY_TAB_IDENTITY: Record<string, { label: string; lead: string }> = {
  [HilosPages.I18N_COUNTRY]: { label: 'Country', lead: COUNTRY_OWNER_LEAD },
  [HilosPages.I18N_COUNTRY_NAMES]: {
    label: 'Country names',
    lead: 'How this country is named in each language.',
  },
}

/**
 * What a country tab answers with beside its card: the tab's own catalog label
 * and lead, the country as the owner (the catalog gives it no icon), the chain
 * through Countries ending at the country (not at Names), the Overview · Names
 * row and no child cards.
 *
 * @param page The country tab that subscribed.
 */
function countryTabAnswer(page: string): Record<string, unknown> {
  const tab = COUNTRY_TAB_IDENTITY[page]!

  return {
    pageLabel: tab.label,
    pageLead: tab.lead,
    pageHeadOwner: {
      page: HilosPages.I18N_COUNTRY,
      label: 'Country',
      lead: COUNTRY_OWNER_LEAD,
    },
    pageBreadcrumb: [
      { page: HilosPages.DASHBOARD, label: 'Hilos' },
      { page: HilosPages.I18N, label: 'Internationalization' },
      { page: HilosPages.I18N_COUNTRIES, label: 'Countries' },
      { page: HilosPages.I18N_COUNTRY, label: 'Country' },
    ],
    pageTabs: [
      { page: HilosPages.I18N_COUNTRY, label: 'Overview' },
      { page: HilosPages.I18N_COUNTRY_NAMES, label: 'Names' },
    ],
    pageChildren: [],
  }
}

/**
 * Answer the way a country tab does beside its card
 * ({@link countryTabAnswer}).
 *
 * @param scope The page scope the answer lands in.
 * @param page The country tab that subscribed.
 */
export function answerAsCountryTab(scope: Scope, page: string): void {
  for (const [key, value] of Object.entries(countryTabAnswer(page))) {
    scope.data.set(key, value)
  }
}

/** The section root answer metadata: the shared head hilos_i18n and the Overview · Languages · Countries tabs. */
export function i18nSectionAnswer(): Record<string, unknown> {
  return {
    pageLabel: 'Internationalization',
    pageLead: 'Languages, countries, locales, and translation screens.',
    pageHeadOwner: {
      page: HilosPages.I18N,
      label: 'Internationalization',
      lead: 'Languages, countries, locales, and translation screens.',
      icon: 'bi-translate',
    },
    pageBreadcrumb: [
      { page: HilosPages.DASHBOARD, label: 'Hilos' },
      { page: HilosPages.I18N, label: 'Internationalization' },
    ],
    pageTabs: [
      { page: HilosPages.I18N, label: 'Overview' },
      { page: HilosPages.I18N_LANGUAGES, label: 'Languages' },
      { page: HilosPages.I18N_COUNTRIES, label: 'Countries' },
    ],
    pageChildren: [],
  }
}

/** Answer as the backend internationalization overview catalog does. */
export function answerAsI18nSection(scope: Scope): void {
  for (const [key, value] of Object.entries(i18nSectionAnswer())) {
    scope.data.set(key, value)
  }
}

/** The language's catalog lead: the owner's, and the Overview tab's own. */
const LANGUAGE_OWNER_LEAD =
  'A single language: code, native name, and writing direction.'

/** Each language tab's catalog identity. */
const LANGUAGE_TAB_IDENTITY: Record<string, { label: string; lead: string }> = {
  [HilosPages.I18N_LANGUAGE]: {
    label: 'Language',
    lead: LANGUAGE_OWNER_LEAD,
  },
  [HilosPages.I18N_LANGUAGE_NAMES]: {
    label: 'Language names',
    lead: 'How this language is named in each of the other languages.',
  },
  [HilosPages.I18N_LANGUAGE_LOCALES]: {
    label: 'Language locales',
    lead: 'Formats of this language, per country.',
  },
}

/** The page reply metadata of the language catalog owner and its tabs. */
function languageTabAnswer(page: string): Record<string, unknown> {
  const tab = LANGUAGE_TAB_IDENTITY[page]!

  return {
    pageLabel: tab.label,
    pageLead: tab.lead,
    pageHeadOwner: {
      page: HilosPages.I18N_LANGUAGE,
      label: 'Language',
      lead: LANGUAGE_OWNER_LEAD,
    },
    pageBreadcrumb: [
      { page: HilosPages.DASHBOARD, label: 'Hilos' },
      { page: HilosPages.I18N, label: 'Internationalization' },
      { page: HilosPages.I18N_LANGUAGES, label: 'Languages' },
      { page: HilosPages.I18N_LANGUAGE, label: 'Language' },
    ],
    pageTabs: [
      { page: HilosPages.I18N_LANGUAGE, label: 'Overview' },
      { page: HilosPages.I18N_LANGUAGE_NAMES, label: 'Names' },
      { page: HilosPages.I18N_LANGUAGE_LOCALES, label: 'Locales' },
    ],
    pageChildren: [],
  }
}

/** Answer as the backend language catalog does beside its card. */
export function answerAsLanguageTab(scope: Scope, page: string): void {
  for (const [key, value] of Object.entries(languageTabAnswer(page))) {
    scope.data.set(key, value)
  }
}

/** The list pages of the bench, whose address names no subject. */
const LIST_PAGES: readonly string[] = [
  HilosPages.I18N_LANGUAGES,
  HilosPages.I18N_COUNTRIES,
]

/** The languages table, for every other page of the bench. */
const LANGUAGES_TABLE = { tableKey: 'hilosI18nLanguages', slot: 'language' }

/**
 * The key a row of a bench table travels under.
 *
 * @param row The row.
 */
function benchRowKey(row: BenchRow): string {
  return row.rowKey
}

const releases: (() => void)[] = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
  hilosToasts.clear()
  document.body.innerHTML = ''
})

/**
 * One bench: the context, the navigator and the frames of one language or
 * country page.
 *
 * @param page The page the bench answers for.
 * @param rows The rows the page's table window carries.
 * @param viewer Whether this node shows the admin section in the view mode.
 */
export function i18nBench(
  page: string = HilosPages.I18N_LANGUAGE,
  rows: readonly BenchRow[] = [language],
  viewer = false,
) {
  const table = BENCH_TABLES[page] ?? LANGUAGES_TABLE
  const listeners = new Map<string, Set<(frame: never) => void>>()
  const calls: { action: string; payload: unknown; requestId: string }[] = []
  const focuses: string[] = []
  const scopes = new ScopeManager()
  const scope = scopes.openPage(page)
  scopes.session.data.set('adminViewMode', viewer)
  const releaseAccess = bindAdminAccess(scopes)
  const emit = (event: string, frame: unknown): void => {
    for (const listener of listeners.get(event) ?? []) listener(frame as never)
  }
  const windowOf = (next: readonly BenchRow[]) => ({
    rows: next.map((row) => ({
      rowKey: benchRowKey(row),
      slots: { [table.slot]: row },
    })),
    limit: 100,
  })
  // The window server answers every window request with the rows standing then.
  const windows = createTableWindowServer({
    page,
    tables: { [table.tableKey]: windowOf(rows) },
  })
  const unregister = vi.fn(windows.connection.unregisterTableWindow)
  /** Change the rows of the set and send them as a window nobody asked for. */
  const pushWindow = (next: readonly BenchRow[] = rows): void => {
    windows.tables[table.tableKey] = windowOf(next)
    windows.snapshot(table.tableKey)
  }
  const connection = {
    on(event: string, listener: (frame: never) => void) {
      const group = listeners.get(event) ?? new Set()
      listeners.set(event, group)
      group.add(listener)
      const stopWindows = windows.connection.on(event, listener)
      return () => {
        stopWindows()
        group.delete(listener)
      }
    },
    registerTableWindow: windows.connection.registerTableWindow,
    unregisterTableWindow: unregister,
    tableWindowDescriptors: windows.connection.tableWindowDescriptors,
    sendTableViewport: windows.connection.sendTableViewport,
    sendTableRendered: () => true,
    sendTableRowFocus(_page: string, _table: string, key: string) {
      focuses.push(key)
      return true
    },
    sendAction(action: string, payload: unknown, requestId: string) {
      calls.push({ action, payload, requestId })
      return true
    },
  } as unknown as HilosConnection
  const actions = new ActionLifecycle(connection)
  const context: HilosI18nLanguageContext = { connection, scopes, actions }
  const route = createSignal<PageRouteMatch>({
    page,
    params: LIST_PAGES.includes(page)
      ? {}
      : COUNTRY_PAGES.includes(page)
        ? { countryId: '102' }
        : { languageId: '19' },
    admin: true,
  })
  const loading = createSignal(true)
  const navigate = vi.fn()
  const paths = {
    resolvePath: (key: string, params?: Record<string, string>) => {
      const card = `/hilos/i18n/language/${params?.['languageId']}`
      if (key === HilosPages.I18N_LANGUAGES) return '/hilos/i18n/languages'
      if (key === HilosPages.I18N_LANGUAGE) return card
      if (key === HilosPages.I18N_LANGUAGE_NAMES) return `${card}/names`
      if (key === HilosPages.I18N_LANGUAGE_LOCALES) return `${card}/locales`
      const countryCard = `/hilos/i18n/country/${params?.['countryId']}`
      if (key === HilosPages.I18N_COUNTRIES) return '/hilos/i18n/countries'
      if (key === HilosPages.I18N_COUNTRY) return countryCard
      if (key === HilosPages.I18N_COUNTRY_NAMES) return `${countryCard}/names`
      return undefined
    },
  }
  const router = {
    currentRoute: route,
    currentPath: createSignal(
      paths.resolvePath(page, { languageId: '19', countryId: '102' }) ?? '',
    ),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: loading,
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath: (key: string, params?: Record<string, string>) =>
      paths.resolvePath(key, params),
    clearPageError: vi.fn(),
    denyCurrentPage: vi.fn(),
    awaitPageAnswer: vi.fn(),
    onLeave: () => () => {},
    navigate,
    replacePath: vi.fn(),
    start: vi.fn(),
    stop: vi.fn(),
  } as unknown as HilosRouter
  releases.push(() => {
    emit('state', 'disconnected')
    releaseAccess()
  })

  return {
    context,
    scope,
    scopes,
    router,
    route,
    loading,
    navigate,
    paths,
    calls,
    focuses,
    unregister,
    emit,
    pushWindow,
    /** How many listeners the connection holds now. */
    listenerCount: (): number =>
      [...listeners.values()].reduce((sum, group) => sum + group.size, 0),
    /** Set the main card the page answer carries; null or junk clears it. */
    card(value: unknown = languageCard): void {
      if (LANGUAGE_PAGES.includes(page)) {
        answerAsLanguageTab(scope, page)
      } else {
        scope.data.set('pageLabel', 'Language')
        scope.data.set('pageLead', '')
        scope.data.set('pageBreadcrumb', [])
        scope.data.set('pageChildren', [])
      }
      scope.data.set('languageCard', value)
      loading.set(false)
    },
    /**
     * Set the country card the page answer carries; null or junk clears it. A
     * country tab answers beside it with the country's head, every time the
     * same; another page keeps the legacy identity.
     */
    countryCard(value: unknown = countryCard): void {
      if (COUNTRY_PAGES.includes(page)) {
        answerAsCountryTab(scope, page)
      } else {
        scope.data.set('pageLabel', 'Country')
        scope.data.set('pageLead', '')
        scope.data.set('pageBreadcrumb', [])
        scope.data.set('pageChildren', [])
      }
      scope.data.set('countryCard', value)
      loading.set(false)
    },
    /** Set the closed format lists the page answer carries. */
    templates(value: unknown = localeTemplates): void {
      scope.data.set('localeTemplates', value)
    },
    /** Send one live change of a row of the page's table. */
    delta(row: BenchRow, kind = 'row_updated'): void {
      const rowKey = benchRowKey(row)
      emit('tableViewportDelta', {
        data: {
          page,
          tableKey: table.tableKey,
          kind,
          rowKey,
          ...(kind === 'row_removed'
            ? { reason: 'deleted' }
            : { row: { rowKey, slots: { [table.slot]: row } } }),
        },
      })
    },
    /** Answer one sent action with `::success`. */
    succeed(index = 0, message = 'Server success'): void {
      const call = calls[index]!
      emit('actionSuccess', {
        action: call.action,
        requestId: call.requestId,
        message,
      })
    },
    /** Answer one sent action with a refusal. */
    refuse(index = 0, reason = 'Server refused the language'): void {
      const call = calls[index]!
      emit('actionError', {
        action: call.action,
        requestId: call.requestId,
        reason,
        errorType: 'ValidationException',
        errorDetail: 'The dependency appeared',
      })
    },
  }
}

/** A bench as {@link i18nBench} returns it. */
export type I18nBench = ReturnType<typeof i18nBench>

/**
 * The country's name as the core identity projects it from the bench's page
 * scope: the owner's label and the last breadcrumb entry's.
 *
 * @param bench The bench whose navigator projects the identity.
 */
export function countryName(bench: I18nBench): (string | undefined)[] {
  const identity = bench.router.pageIdentity.get()

  return [identity?.pageHeadOwner?.label, identity?.breadcrumb.at(-1)?.label]
}

/** The language's name as projected onto its owner and final breadcrumb. */
export function languageName(bench: I18nBench): (string | undefined)[] {
  const identity = bench.router.pageIdentity.get()

  return [identity?.pageHeadOwner?.label, identity?.breadcrumb.at(-1)?.label]
}

/** The last breadcrumb entry's own text as drawn, without its silent separator. */
export function lastCrumb(): string | undefined {
  const entry = document.querySelector(
    '[data-id="hilos-breadcrumb"] li:last-child',
  )

  return entry === null
    ? undefined
    : [...entry.childNodes]
        .filter((node) => node.nodeType === Node.TEXT_NODE)
        .map((node) => node.textContent)
        .join('')
        .trim()
}

/**
 * Mount a component over a bench, with its inputs set before the first render.
 *
 * @param component The component to mount.
 * @param bench The bench whose navigator the component reads.
 * @param inputs The inputs to set, by name.
 * @param providers Further providers of the test module.
 */
export function mountOver<T>(
  component: Type<T>,
  bench: I18nBench,
  inputs: Record<string, unknown>,
  providers: Provider[] = [],
) {
  TestBed.configureTestingModule({
    providers: [
      { provide: HILOS_ROUTER, useValue: bench.router },
      ...providers,
    ],
  })
  const fixture = TestBed.createComponent(component)
  for (const [name, value] of Object.entries(inputs)) {
    fixture.componentRef.setInput(name, value)
  }
  fixture.detectChanges()
  document.body.append(fixture.nativeElement as HTMLElement)

  return driver(fixture)
}

/**
 * A country tab as an app mounts it: the routed outlet over the real navigator
 * and page subscription, with the bench's connection and action lifecycle
 * underneath. A refusal then reaches the tab the way the server's does — the
 * error is set and the page scope emptied under it (HIL-1600) — so a window
 * loses its source because the scope went, not because a test cleared it.
 *
 * @param page The country tab's page key.
 * @param tab The tab's page component, given the bench's context.
 * @param rows The rows its table window serves.
 */
export function liveCountryTab(
  page: string,
  tab: Type<unknown>,
  rows: readonly BenchRow[] = [],
) {
  const bench = i18nBench(page, rows)
  const subscription = new PageSubscription(
    {
      state: 'connected',
      reconnectDragging: false,
      send: () => true,
      on: () => () => {},
      forgetPageFrames: () => {},
      tableWindowDescriptors: () => ({}),
    },
    bench.scopes,
  )
  let path = bench.paths.resolvePath(page, { countryId: '102' }) ?? ''
  const navigation = createHilosRouter(createAppPageRouter({}), subscription, {
    pathname: () => path,
    pushState: (next) => {
      path = next
    },
    replaceState: (next) => {
      path = next
    },
    onPopState: () => () => {},
  })
  navigation.start()
  releases.push(navigation.stop)
  const mounted = vi.fn()

  // What the app maps the page key to: the tab over the bench's context. Its
  // construction is the tab's mount, so a held page is one that never counts
  // again.
  @Component({
    selector: 'test-country-tab',
    imports: [NgComponentOutlet],
    template: `
      <ng-container
        [ngComponentOutlet]="tab"
        [ngComponentOutletInputs]="inputs"
      />
    `,
  })
  class CountryTab {
    protected readonly tab = tab
    protected readonly inputs = { context: bench.context }

    constructor() {
      mounted()
    }
  }

  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: navigation }],
  })
  const fixture = TestBed.createComponent(HilosView)
  fixture.componentRef.setInput('pages', { [page]: CountryTab })
  fixture.detectChanges()
  document.body.append(fixture.nativeElement as HTMLElement)
  const view = driver(fixture)

  return {
    ...view,
    context: bench.context,
    scopes: bench.scopes,
    calls: bench.calls,
    succeed: bench.succeed,
    subscription,
    navigation,
    mounted,
    /** The address the navigator stands on now. */
    path: (): string => path,
    /**
     * Answer the subscription the way the tab does: the country's head beside
     * its card.
     *
     * @param card The card the answer carries.
     */
    async answer(card: HilosI18nCountryCard = countryCard): Promise<void> {
      await view.settle(() => {
        subscription.ingestPageResponse(page, {
          data: { ...countryTabAnswer(page), [COUNTRY_CARD_DATA]: card },
        })
      })
    },
    /**
     * Refuse the subscription the way the server's subscription_page_error does.
     *
     * @param error The refusal.
     */
    async refuse(error: PageSubscriptionError): Promise<void> {
      await view.settle(() => {
        subscription.handleSubscriptionError(error)
      })
    },
  }
}

/** A live tab as {@link liveCountryTab} returns it. */
export type LiveCountryTab = ReturnType<typeof liveCountryTab>

/**
 * The DOM verbs of a mounted fixture; each one renders what it changed.
 *
 * @param fixture The mounted fixture.
 */
export function driver<T>(fixture: ComponentFixture<T>) {
  const detect = (): void => fixture.detectChanges()
  const el = <E extends HTMLElement = HTMLElement>(id: string): E | null =>
    document.querySelector<E>(`[data-id="${id}"]`)

  return {
    fixture,
    detect,
    el,
    /** Every node carrying the data-id. */
    all: (id: string): HTMLElement[] => [
      ...document.querySelectorAll<HTMLElement>(`[data-id="${id}"]`),
    ],
    /** Run a change outside the view, then render it. */
    act(change: () => void): void {
      change()
      detect()
    },
    click(id: string): void {
      el(id)!.click()
      detect()
    },
    type(id: string, value: string): void {
      const input = el<HTMLInputElement>(id)!
      input.value = value
      input.dispatchEvent(new Event('input', { bubbles: true }))
      detect()
    },
    toggle(id: string): void {
      el<HTMLInputElement>(id)!.click()
      detect()
    },
    /** Press Enter in the form: the submit event the browser would fire. */
    submit(
      form: HTMLFormElement | null = document.querySelector('form'),
    ): void {
      form!.dispatchEvent(
        new Event('submit', { bubbles: true, cancelable: true }),
      )
      detect()
    },
    escape(): void {
      el('modal')!.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
      )
      detect()
    },
    /** Let the reply of an action land, then render what it changed. */
    async settle(change: () => void = () => {}): Promise<void> {
      change()
      await new Promise((resolve) => setTimeout(resolve, 0))
      detect()
    },
  }
}
