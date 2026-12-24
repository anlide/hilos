import { mount, type VueWrapper } from '@vue/test-utils'
import {
  type TableViewportController,
  createSignal,
  HilosPages,
  ScopeManager,
  pageIdentity,
  hilosToasts,
  type ActionLifecycle,
  type ActionResult,
  type HilosConnection,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'
import {
  HILOS_I18N_LANGUAGE_LOCALES_TABLE,
  LOCALE_TEMPLATES_DATA,
  LANGUAGE_CARD_DATA,
  type HilosI18nLanguageCard,
} from '@hilos/core/admin/i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { markRaw, nextTick } from 'vue'

import { readTextWithoutAriaHidden } from '../../../../../test/breadcrumb.js'
import HilosI18nLanguageLocalesPage from './HilosI18nLanguageLocalesPage.vue'
import HilosI18nLocaleWindow from './HilosI18nLocaleWindow.vue'
import { hilosRouterKey } from '../../../hilosRouterKey.js'

const mounted: VueWrapper[] = []
afterEach(() => {
  for (const view of mounted) view.unmount()
  mounted.length = 0
  hilosToasts.clear()
})

const russianCard: HilosI18nLanguageCard = {
  languageId: 12,
  code: 'ru',
  nativeName: 'Русский',
  rtl: false,
  enabled: true,
  summary: {
    isDefault: false,
    isOwn: false,
    localeCount: 3,
    enabledLocaleCount: 0,
    nameCount: 5,
    countrylessLocale: 'missing',
    canDelete: true,
    deleteReason: null,
  },
}

const formats = {
  date: 'DD.MM.YYYY',
  time: 'HH:mm:ss',
  number: '1 000,00',
  phone: '+XX-XXXX-XXXX',
  address: 'Street, House, City, Index',
  measurement: 'metric',
  collation: 'und',
  firstWeekday: 1,
}
const templates = {
  date: ['DD.MM.YYYY', 'YYYY-MM-DD'],
  time: ['HH:mm:ss'],
  number: ['1 000,00'],
  phone: ['+XX-XXXX-XXXX'],
  address: ['Street, House, City, Index'],
  measurement: ['metric', 'imperial'],
  collation: ['und'],
  firstWeekday: [1, 2, 3, 4, 5, 6, 0],
}

/** The address of the locales page of Russian, a signal so a test can move it to another language. */
function localesRoute() {
  return createSignal<PageRouteMatch>({
    page: HilosPages.I18N_LANGUAGE_LOCALES,
    params: { languageId: '12' },
    admin: true,
  })
}

function router(
  route: ReturnType<typeof localesRoute>,
  scopes: ScopeManager,
  pageLoading = createSignal(false),
): HilosRouter {
  answerAsLanguage(scopes)
  return {
    currentRoute: route,
    currentPath: createSignal('/hilos/i18n/language/12/locales'),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading,
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath: (page, params) => {
      const base = `/hilos/i18n/language/${params?.languageId}`
      if (page === HilosPages.I18N_LANGUAGE) return base
      if (page === HilosPages.I18N_LANGUAGE_NAMES) return `${base}/names`
      if (page === HilosPages.I18N_LANGUAGE_LOCALES) return `${base}/locales`
      return undefined
    },
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: () => {},
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
}

/** A connection stub that hands the locales window to the page and records the filters asked for. */
function makeConnection(): {
  connection: HilosConnection
  pushWindow: (rows: Record<string, unknown>[]) => void
  filters: Record<string, unknown>[]
  focused: string[]
  delta: (row: Record<string, unknown>) => void
} {
  const windowListeners: ((signal: { data: unknown }) => void)[] = []
  const deltaListeners: ((signal: { data: unknown }) => void)[] = []
  const filters: Record<string, unknown>[] = []
  const focused: string[] = []
  const connection = {
    on(event: string, listener: (signal: never) => void): () => void {
      if (event === 'tableWindow') {
        windowListeners.push(
          listener as unknown as (signal: { data: unknown }) => void,
        )
      }
      if (event === 'tableViewportDelta') {
        deltaListeners.push(
          listener as unknown as (signal: { data: unknown }) => void,
        )
      }
      return () => {}
    },
    sendTableRendered(): void {},
    sendTableRowFocus(_page: string, _tableKey: string, rowKey: string): void {
      focused.push(rowKey)
    },
    registerTableWindow(
      _key: string,
      controller: TableViewportController<unknown>,
    ): void {
      controller.ingestSubscriptionWindow(
        [],
        0,
        true,
        null,
        null,
        100,
        undefined,
        {},
        [],
      )
    },
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(
      _page: string,
      _tableKey: string,
      descriptor: { filter?: Record<string, unknown> },
    ): void {
      filters.push(descriptor.filter ?? {})
    },
  } as unknown as HilosConnection

  return {
    connection,
    pushWindow(rows: Record<string, unknown>[]): void {
      for (const listener of windowListeners) {
        listener({
          data: {
            page: HilosPages.I18N_LANGUAGE_LOCALES,
            tableKey: HILOS_I18N_LANGUAGE_LOCALES_TABLE,
            rows: rows.map((slot) => ({
              rowKey: String(slot.rowKey),
              slots: { locale: slot },
            })),
            totalCount: rows.length,
            hasRowsBefore: false,
            hasRowsAfter: false,
            sort: [],
          },
        })
      }
    },
    filters,
    focused,
    delta(row: Record<string, unknown>): void {
      for (const listener of deltaListeners) {
        listener({
          data: {
            page: HilosPages.I18N_LANGUAGE_LOCALES,
            tableKey: HILOS_I18N_LANGUAGE_LOCALES_TABLE,
            kind: 'row_updated',
            rowKey: row.rowKey,
            row: { rowKey: row.rowKey, slots: { locale: row } },
          },
        })
      }
    },
  }
}

/** One pair as the backend puts it on the wire. */
function pair(
  rowKey: string,
  countryCode: string | null,
  countryName: string | null,
  enabled: boolean | null,
): Record<string, unknown> {
  const countryId =
    countryCode === null
      ? null
      : ({ ad: 142, by: 149, ua: 108 } as Record<string, number>)[countryCode]!
  return {
    languageId: 12,
    countryId,
    localeId: enabled === null ? null : 12000 + (countryId ?? 0),
    rowKey: `12:${countryId ?? 'null'}`,
    countryCode,
    countryName,
    localeCode: enabled === null ? null : rowKey,
    enabled,
    isCountryDefault: false,
    formats: enabled === null ? null : formats,
    catalogFormats: rowKey === 'ru-AD' ? null : formats,
  }
}

/** The locales page of Russian: its own locale on, Ukraine's off, and Andorra and Belarus without a locale. */
async function mountPage(actions = {} as ActionLifecycle) {
  const { connection, pushWindow, filters, focused, delta } = makeConnection()
  const route = localesRoute()
  const scopes = new ScopeManager()
  const scope = scopes.openPage(HilosPages.I18N_LANGUAGE_LOCALES)
  scope.data.set(LANGUAGE_CARD_DATA, russianCard)
  scope.data.set(LOCALE_TEMPLATES_DATA, templates)
  const wrapper = mount(HilosI18nLanguageLocalesPage, {
    props: { context: markRaw({ connection, scopes, actions }) },
    attachTo: document.body,
    global: {
      provide: { [hilosRouterKey as symbol]: router(route, scopes) },
    },
  })
  mounted.push(wrapper)
  pushWindow([
    pair('ru', null, null, true),
    pair('ru-AD', 'ad', null, null),
    pair('ru-BY', 'by', 'Беларусь', null),
    pair('ru-UA', 'ua', 'Украина', false),
  ])
  await nextTick()

  return { wrapper, filters, route, scope, scopes, focused, delta }
}

/** The single reply carries the owner's identity, ordered tabs and no child cards.
 * @param scopes The current page scopes.
 */
function answerAsLanguage(scopes: ScopeManager): void {
  const scope = scopes.page()!
  scope.data.set('pageLabel', 'Language')
  scope.data.set('pageHeadOwner', {
    page: HilosPages.I18N_LANGUAGE,
    label: 'Language',
    lead: '',
    icon: null,
  })
  scope.data.set('pageBreadcrumb', [
    { page: HilosPages.DASHBOARD, label: 'Hilos' },
    { page: HilosPages.I18N, label: 'Internationalization' },
    { page: HilosPages.I18N_LANGUAGES, label: 'Languages' },
    { page: HilosPages.I18N_LANGUAGE, label: 'Language' },
  ])
  scope.data.set('pageTabs', [
    { page: HilosPages.I18N_LANGUAGE, label: 'Overview' },
    { page: HilosPages.I18N_LANGUAGE_NAMES, label: 'Names' },
    { page: HilosPages.I18N_LANGUAGE_LOCALES, label: 'Locales' },
  ])
  scope.data.set('pageChildren', [])
}

describe('HilosI18nLanguageLocalesPage', () => {
  it('shows a loading skeleton while the card is loading, with no header or table cells', async () => {
    const { connection } = makeConnection()
    const route = localesRoute()
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.I18N_LANGUAGE_LOCALES)
    const pageLoading = createSignal(true)
    const wrapper = mount(HilosI18nLanguageLocalesPage, {
      props: {
        context: { connection, scopes, actions: {} as ActionLifecycle },
      },
      global: {
        provide: {
          [hilosRouterKey as symbol]: router(route, scopes, pageLoading),
        },
      },
    })
    mounted.push(wrapper)
    await nextTick()

    expect(wrapper.find('[aria-label="Loading language"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="language-head-tile"]').exists()).toBe(false)
    expect(wrapper.find('[data-id^="i18n-locales-"]').exists()).toBe(false)
  })

  it('renders the header and tabs above the locales table once the card arrives', async () => {
    const { wrapper } = await mountPage()

    expect(wrapper.find('[data-id="hilos-page-head-title"]').text()).toBe(
      'Русский',
    )
    expect(wrapper.find('[data-id="language-card-counts"]').exists()).toBe(
      false,
    )

    const localesTab = wrapper.find(
      '[data-id="hilos-page-tab-hilos_i18n_language_locales"]',
    )
    expect(localesTab.attributes('aria-current')).toBe('page')
    expect(localesTab.attributes('href')).toBe(
      '/hilos/i18n/language/12/locales',
    )

    const mainTab = wrapper.find(
      '[data-id="hilos-page-tab-hilos_i18n_language"]',
    )
    expect(mainTab.attributes('href')).toBe('/hilos/i18n/language/12')

    expect(wrapper.find('table').exists()).toBe(true)
    expect(
      wrapper.find('[data-id="i18n-locales-view-ru"]').attributes('aria-label'),
    ).toBe('View locale: nothing to edit')
    expect(
      wrapper
        .find('[data-id="i18n-locales-edit-ru-UA"]')
        .attributes('aria-label'),
    ).toBe('Edit locale')
    expect(
      wrapper
        .find('[data-id="i18n-locales-add-ru-AD"]')
        .attributes('aria-label'),
    ).toBe('Add locale')

    const inputs = wrapper.findAll('input')
    for (const input of inputs) {
      expect(input.attributes('type')).toBe('checkbox')
      expect(input.attributes('disabled')).toBeDefined()
    }
  })

  it('keeps one named head and table, live direction and badges, and disposes its scoped name', async () => {
    const s = await mountPage()
    expect(s.wrapper.findAll('h1')).toHaveLength(1)
    expect(s.wrapper.get('table').attributes('aria-labelledby')).toBe(
      s.wrapper.get('h1').attributes('id'),
    )
    s.scope.data.set(LANGUAGE_CARD_DATA, {
      ...russianCard,
      nativeName: 'Live name',
      rtl: true,
      summary: { ...russianCard.summary, isDefault: true, isOwn: true },
    })
    await nextTick()
    expect(s.wrapper.get('h1').text()).toBe('Live name')
    expect(
      readTextWithoutAriaHidden(
        s.wrapper.get('[data-id="hilos-breadcrumb"] [aria-current="page"]')
          .element,
      ),
    ).toBe('Live name')
    expect(s.wrapper.get('[data-id="language-head-direction"]').text()).toBe(
      'Right to left',
    )
    for (const id of ['default', 'own'])
      expect(
        s.wrapper
          .get(`[data-id="language-head-${id}"] i`)
          .attributes('aria-hidden'),
      ).toBe('true')
    for (const id of [
      'language-card-header',
      'language-card-tabs',
      'language-card-counts',
      'hilos-admin-children',
    ])
      expect(s.wrapper.find(`[data-id="${id}"]`).exists()).toBe(false)
    const identity = pageIdentity(s.scopes)
    const foreign = s.scopes.openPage(HilosPages.I18N_COUNTRY)
    answerAsLanguage(s.scopes)
    foreign.data.set(LANGUAGE_CARD_DATA, {
      ...russianCard,
      nativeName: 'Foreign',
    })
    expect(identity.get()?.pageHeadOwner?.label).toBe('Language')
    s.wrapper.unmount()
    s.scopes
      .openPage(HilosPages.I18N_LANGUAGE_LOCALES)
      .data.set(LANGUAGE_CARD_DATA, russianCard)
    answerAsLanguage(s.scopes)
    expect(identity.get()?.pageHeadOwner?.label).toBe('Language')
  })

  it('says language details are no longer available when the card is cleared after deletion', async () => {
    const { wrapper, scope } = await mountPage()

    scope.data.set(LANGUAGE_CARD_DATA, [])
    await nextTick()

    expect(wrapper.find('[data-id="language-card-unavailable"]').text()).toBe(
      'Language details are no longer available.',
    )
    expect(wrapper.find('[data-id="language-head-tile"]').exists()).toBe(false)
    expect(wrapper.find('table').exists()).toBe(false)
  })

  it('keeps an opened locale draft visible when its language card disappears', async () => {
    const { wrapper, scope } = await mountPage()
    await wrapper.find('[data-id="i18n-locales-edit-ru-UA"]').trigger('click')
    await nextTick()
    expect(
      document.querySelector('[data-id="i18n-locale-window"]'),
    ).not.toBeNull()

    scope.data.set(LANGUAGE_CARD_DATA, [])
    await nextTick()
    expect(wrapper.find('[data-id="language-card-unavailable"]').exists()).toBe(
      true,
    )
    expect(
      document.querySelector('[data-id="i18n-locale-window"]'),
    ).not.toBeNull()
    wrapper.unmount()
  })

  it('asks for the window of another language when the address moves to it', async () => {
    const { filters, route, scope } = await mountPage()

    route.set({
      page: HilosPages.I18N_LANGUAGE_LOCALES,
      params: { languageId: '11' },
      admin: true,
    })
    await nextTick()

    scope.data.set(LANGUAGE_CARD_DATA, {
      ...russianCard,
      languageId: 11,
      code: 'en',
    })
    await nextTick()
    expect(filters.at(-1)).toEqual({ language: 11 })
  })

  it('says "— no country" on the row of the language alone', async () => {
    const { wrapper } = await mountPage()

    expect(wrapper.find('[data-id="i18n-locales-country-ru"]').text()).toBe(
      '— no country',
    )
    expect(wrapper.find('[data-id="i18n-locales-code-ru"]').text()).toBe('ru')
  })

  it('shows a country by its code in capitals and its name, or by its code alone', async () => {
    const { wrapper } = await mountPage()
    const belarus = wrapper.find('[data-id="i18n-locales-country-ru-BY"]')
    const andorra = wrapper.find('[data-id="i18n-locales-country-ru-AD"]')

    expect(belarus.find('.text-uppercase').text()).toBe('by')
    expect(belarus.text()).toContain('Беларусь')
    expect(andorra.find('.text-uppercase').text()).toBe('ad')
    expect(andorra.text()).toBe('ad')
  })

  it('says "No locale" where the pair has none, with no tick', async () => {
    const { wrapper } = await mountPage()

    expect(wrapper.find('[data-id="i18n-locales-none-ru-AD"]').text()).toBe(
      'No locale',
    )
    expect(wrapper.find('[data-id="i18n-locales-code-ru-AD"]').exists()).toBe(
      false,
    )
    expect(
      wrapper.find('[data-id="i18n-locales-enabled-ru-AD"]').exists(),
    ).toBe(false)
  })

  it('shows the switch as a disabled tick named "Enabled"', async () => {
    const { wrapper } = await mountPage()
    const own = wrapper.find('[data-id="i18n-locales-enabled-ru"]')
    const ukraine = wrapper.find('[data-id="i18n-locales-enabled-ru-UA"]')

    expect(own.attributes('disabled')).toBeDefined()
    expect(own.attributes('aria-label')).toBe('Enabled')
    expect(own.attributes('title')).toBeUndefined()
    expect((own.element as HTMLInputElement).checked).toBe(true)
    expect(ukraine.attributes('disabled')).toBeDefined()
    expect((ukraine.element as HTMLInputElement).checked).toBe(false)
  })

  it('mutes the text of a switched-off locale with the secondary color, never with opacity', async () => {
    const { wrapper } = await mountPage()
    const country = wrapper.find('[data-id="i18n-locales-country-ru-UA"]')
    const code = wrapper.find('[data-id="i18n-locales-code-ru-UA"]')

    expect(country.classes()).toContain('text-body-secondary')
    expect(code.classes()).toContain('text-body-secondary')
    expect(wrapper.find('.opacity-50').exists()).toBe(false)
  })

  it('leaves a switched-on locale and a pair without one unmuted', async () => {
    const { wrapper } = await mountPage()

    expect(
      wrapper.find('[data-id="i18n-locales-code-ru"]').classes(),
    ).not.toContain('text-body-secondary')
    expect(
      wrapper.find('[data-id="i18n-locales-country-ru-BY"]').classes(),
    ).not.toContain('text-body-secondary')
  })

  it('offers deletion for existing locales only, beside edit or view', async () => {
    const { wrapper } = await mountPage()
    for (const key of ['ru', 'ru-UA']) {
      const button = wrapper.get(`[data-id="i18n-locales-delete-${key}"]`)
      expect(button.attributes('aria-label')).toBe(`Delete locale ${key}`)
      expect(button.attributes('title')).toBe(`Delete locale ${key}`)
      expect(button.classes()).toContain('btn-outline-danger')
    }
    expect(wrapper.find('[data-id="i18n-locales-delete-ru-AD"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="i18n-locales-delete-ru-BY"]').exists()).toBe(
      false,
    )
  })

  it('freezes the fresh focused row, keeps the locale window mounted and releases on cancel/unmount', async () => {
    const s = await mountPage()
    const localeWindow = s.wrapper.findComponent(HilosI18nLocaleWindow).vm.$
    const opener = s.wrapper.get('[data-id="i18n-locales-delete-ru-UA"]')
    s.delta(pair('ru-UA', 'ua', 'Fresh country', false))
    await opener.trigger('click')
    expect(s.focused).toEqual(['12:108'])
    expect(document.body.textContent).toContain(
      'Delete locale · Русский in Fresh country',
    )
    expect(s.wrapper.findComponent(HilosI18nLocaleWindow).vm.$).toBe(
      localeWindow,
    )
    s.delta(pair('ru-UA', 'ua', 'Another country label', false))
    await nextTick()
    expect(document.body.textContent).toContain(
      'Delete locale · Русский in Fresh country',
    )
    await s.wrapper.get('[data-id="i18n-locales-edit-ru-UA"]').trigger('click')
    expect(document.querySelector('[data-id="i18n-locale-window"]')).toBeNull()
    document
      .querySelector<HTMLButtonElement>(
        '[data-id="i18n-locale-delete-cancel"]',
      )!
      .click()
    await nextTick()
    await nextTick()
    expect(s.focused).toEqual(['12:108', ''])
    await opener.trigger('click')
    s.wrapper.unmount()
    expect(s.focused).toEqual(['12:108', '', '12:108', ''])
  })

  it('does not open a stale trash control when the pair has already lost its locale', async () => {
    const s = await mountPage()
    const opener = s.wrapper.get('[data-id="i18n-locales-delete-ru-UA"]')
    s.delta(pair('ru-UA', 'ua', 'Украина', null))
    await opener.trigger('click')
    expect(
      document.querySelector('[data-id="i18n-locale-delete-window"]'),
    ).toBeNull()
    expect(s.focused).toEqual(['12:108', ''])
    expect(s.wrapper.find('[data-id="i18n-locales-add-ru-UA"]').exists()).toBe(
      true,
    )
  })

  it.each(['locale', 'formats', 'language', 'other-language'] as const)(
    'holds the idle confirmation when its %s disappears',
    async (gone) => {
      const s = await mountPage()
      await s.wrapper
        .get('[data-id="i18n-locales-delete-ru-UA"]')
        .trigger('click')
      if (gone === 'locale') s.delta(pair('ru-UA', 'ua', 'Украина', null))
      if (gone === 'formats')
        s.delta({ ...pair('ru-UA', 'ua', 'Украина', false), formats: null })
      if (gone === 'language') s.scope.data.set(LANGUAGE_CARD_DATA, [])
      if (gone === 'other-language')
        s.scope.data.set(LANGUAGE_CARD_DATA, {
          ...russianCard,
          languageId: 11,
          code: 'en',
        })
      await nextTick()
      expect(
        document.querySelector('[data-id="i18n-locale-delete-window"]'),
      ).not.toBeNull()
      expect(document.body.textContent).toContain('Deleted elsewhere.')
      expect(
        document.querySelector<HTMLButtonElement>(
          '[data-id="i18n-locale-delete-confirm"]',
        )!.disabled,
      ).toBe(true)
      expect(s.focused).toEqual(
        gone === 'language' || gone === 'other-language'
          ? ['12:108', '']
          : ['12:108'],
      )
    },
  )

  it('keeps confirmation available after enabled and country-default change', async () => {
    const s = await mountPage()
    await s.wrapper
      .get('[data-id="i18n-locales-delete-ru-UA"]')
      .trigger('click')
    s.delta({ ...pair('ru-UA', 'ua', 'Украина', true), isCountryDefault: true })
    await nextTick()
    expect(
      document.querySelector<HTMLButtonElement>(
        '[data-id="i18n-locale-delete-confirm"]',
      )!.disabled,
    ).toBe(false)
    expect(document.body.textContent).not.toContain('Deleted elsewhere.')
  })

  it('keeps its pending action through pair and card echoes and releases only on success', async () => {
    let settle: (result: ActionResult) => void = () => {}
    const done = new Promise<ActionResult>((resolve) => {
      settle = resolve
    })
    const dispatch = vi.fn(() => ({
      requestId: 'delete',
      loading: createSignal(false),
      done,
    }))
    const s = await mountPage({ dispatch } as unknown as ActionLifecycle)
    await s.wrapper.get('[data-id="i18n-locales-delete-ru"]').trigger('click')
    document
      .querySelector<HTMLButtonElement>(
        '[data-id="i18n-locale-delete-confirm"]',
      )!
      .click()
    expect(dispatch).toHaveBeenCalledWith('hilos_i18n_locale_delete', {
      languageId: 12,
      countryId: null,
      localeId: 12000,
    })
    s.delta(pair('ru', null, null, null))
    s.scope.data.set(LANGUAGE_CARD_DATA, {
      ...russianCard,
      summary: { ...russianCard.summary, localeCount: 2 },
    })
    await nextTick()
    expect(
      s.wrapper.getComponent(HilosI18nLocaleWindow).props('card'),
    ).toMatchObject({
      summary: { localeCount: 2, nameCount: 5 },
    })
    expect(s.wrapper.find('[data-id="language-card-counts"]').exists()).toBe(
      false,
    )
    expect(s.wrapper.get('[data-id="i18n-locales-none-ru"]').text()).toBe(
      'No locale',
    )
    expect(s.wrapper.find('[data-id="i18n-locales-add-ru"]').exists()).toBe(
      true,
    )
    for (const control of ['enabled', 'view', 'edit', 'delete']) {
      expect(
        s.wrapper.find(`[data-id="i18n-locales-${control}-ru"]`).exists(),
      ).toBe(false)
    }
    s.scope.data.set(LANGUAGE_CARD_DATA, [])
    await nextTick()
    expect(
      document.querySelector('[data-id="i18n-locale-delete-window"]'),
    ).not.toBeNull()
    expect(document.body.textContent).not.toContain('Deleted elsewhere.')
    expect(s.focused).toEqual(['12:null', ''])
    settle({ message: 'Locale deleted.' })
    await nextTick()
    await nextTick()
    await nextTick()
    expect(
      document.querySelector('[data-id="i18n-locale-delete-window"]'),
    ).toBeNull()
    expect(s.focused).toEqual(['12:null', ''])
  })
})
