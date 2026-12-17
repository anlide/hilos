import { mount, type VueWrapper } from '@vue/test-utils'
import {
  createSignal,
  bindAdminAccess,
  HilosPages,
  ScopeManager,
  pageIdentity,
  type ActionLifecycle,
  type HilosConnection,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'
import {
  HILOS_I18N_LANGUAGE_NAME_DELETE_COPY,
  LANGUAGE_CARD_DATA,
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
} from '@hilos/core/admin/i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { markRaw, nextTick } from 'vue'

import { readTextWithoutAriaHidden } from '../../../../../test/breadcrumb.js'
import HilosI18nLanguageNamesPage from './HilosI18nLanguageNamesPage.vue'
import HilosI18nLanguageNameDelete from './HilosI18nLanguageNameDelete.vue'
import HilosI18nLanguageNameWindow from './HilosI18nLanguageNameWindow.vue'
import HilosI18nNamesTable from './HilosI18nNamesTable.vue'
import { hilosRouterKey } from '../../../hilosRouterKey.js'

const testCard: HilosI18nLanguageCard = {
  languageId: 46,
  code: 'qx',
  nativeName: 'Test language',
  rtl: false,
  enabled: true,
  summary: {
    isDefault: false,
    isOwn: true,
    localeCount: 2,
    enabledLocaleCount: 0,
    nameCount: 4,
    countrylessLocale: 'missing',
    canDelete: true,
    deleteReason: null,
  },
}

function makeRouter(
  scopes: ScopeManager,
  pageLoading = createSignal(false),
): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.I18N_LANGUAGE_NAMES,
      params: { languageId: '46' },
      admin: true,
    }),
    currentPath: createSignal('/hilos/i18n/language/46/names'),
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

function makeContext(scopes: ScopeManager): HilosI18nLanguageContext {
  answerAsLanguage(scopes)
  const listeners: Array<(frame: never) => void> = []
  const connection = {
    on(event: string, listener: (frame: never) => void): () => void {
      if (event === 'tableWindow') listeners.push(listener)
      return () => {}
    },
    registerTableWindow() {},
    unregisterTableWindow() {},
    sendTableViewport() {},
    sendTableRendered() {},
    sendTableRowFocus: vi.fn(),
  } as unknown as HilosConnection

  return {
    connection,
    scopes,
    actions: {} as ActionLifecycle,
  }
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

describe('HilosI18nLanguageNamesPage', () => {
  it('shows a loading skeleton while the card is loading, with no header or table', async () => {
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.I18N_LANGUAGE_NAMES)
    const pageLoading = createSignal(true)
    const wrapper = mount(HilosI18nLanguageNamesPage, {
      props: { context: markRaw(makeContext(scopes)) },
      global: {
        provide: {
          [hilosRouterKey as symbol]: makeRouter(scopes, pageLoading),
        },
      },
    })
    await nextTick()

    expect(wrapper.find('[aria-label="Loading language"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="language-head-tile"]').exists()).toBe(false)
    expect(wrapper.find('table').exists()).toBe(false)
  })

  it('renders the header and tabs above the names table once the card arrives', async () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage(HilosPages.I18N_LANGUAGE_NAMES)
    scope.data.set(LANGUAGE_CARD_DATA, testCard)
    const wrapper = mount(HilosI18nLanguageNamesPage, {
      props: { context: markRaw(makeContext(scopes)) },
      global: {
        provide: { [hilosRouterKey as symbol]: makeRouter(scopes) },
      },
    })
    await nextTick()

    expect(wrapper.find('[data-id="hilos-page-head-title"]').text()).toBe(
      'Test language',
    )
    expect(wrapper.find('[data-id="language-card-counts"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id^="language-overview-"]').exists()).toBe(false)
    expect(wrapper.findAll('h1')).toHaveLength(1)
    expect(wrapper.get('table').attributes('aria-labelledby')).toBe(
      wrapper.get('h1').attributes('id'),
    )

    const namesTab = wrapper.find(
      '[data-id="hilos-page-tab-hilos_i18n_language_names"]',
    )
    expect(namesTab.attributes('aria-current')).toBe('page')
    expect(namesTab.attributes('href')).toBe('/hilos/i18n/language/46/names')

    const mainTab = wrapper.find(
      '[data-id="hilos-page-tab-hilos_i18n_language"]',
    )
    expect(mainTab.attributes('href')).toBe('/hilos/i18n/language/46')

    expect(wrapper.find('table').exists()).toBe(true)
    expect(wrapper.findAll('button')).toHaveLength(0)
    expect(wrapper.findAll('input')).toHaveLength(0)
  })

  it('updates the shared name in place, ignores another page scope and disposes its producer', async () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage(HilosPages.I18N_LANGUAGE_NAMES)
    scope.data.set(LANGUAGE_CARD_DATA, testCard)
    const context = makeContext(scopes)
    const navigation = makeRouter(scopes)
    const wrapper = mount(HilosI18nLanguageNamesPage, {
      props: { context: markRaw(context) },
      global: { provide: { [hilosRouterKey as symbol]: navigation } },
    })
    mounted.push(wrapper)
    await nextTick()
    expect(wrapper.findAll('h1')).toHaveLength(1)
    scope.data.set(LANGUAGE_CARD_DATA, {
      ...testCard,
      nativeName: 'Live name',
      rtl: true,
      summary: { ...testCard.summary, isDefault: true },
    })
    await nextTick()
    expect(wrapper.get('h1').text()).toBe('Live name')
    expect(
      readTextWithoutAriaHidden(
        wrapper.get('[data-id="hilos-breadcrumb"] [aria-current="page"]')
          .element,
      ),
    ).toBe('Live name')
    expect(wrapper.get('[data-id="language-head-direction"]').text()).toBe(
      'Right to left',
    )
    for (const id of ['default', 'own'])
      expect(
        wrapper
          .get(`[data-id="language-head-${id}"] i`)
          .attributes('aria-hidden'),
      ).toBe('true')
    for (const id of [
      'language-card-header',
      'language-card-tabs',
      'language-card-counts',
      'hilos-admin-children',
    ])
      expect(wrapper.find(`[data-id="${id}"]`).exists()).toBe(false)
    const foreign = scopes.openPage(HilosPages.I18N_COUNTRY)
    answerAsLanguage(scopes)
    foreign.data.set(LANGUAGE_CARD_DATA, { ...testCard, nativeName: 'Foreign' })
    expect(navigation.pageIdentity.get()?.pageHeadOwner?.label).toBe('Language')
    wrapper.unmount()
    scopes
      .openPage(HilosPages.I18N_LANGUAGE_NAMES)
      .data.set(LANGUAGE_CARD_DATA, testCard)
    answerAsLanguage(scopes)
    expect(navigation.pageIdentity.get()?.pageHeadOwner?.label).toBe('Language')
  })

  it('says language details are no longer available when the card is cleared after deletion', async () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage(HilosPages.I18N_LANGUAGE_NAMES)
    scope.data.set(LANGUAGE_CARD_DATA, testCard)
    const wrapper = mount(HilosI18nLanguageNamesPage, {
      props: { context: markRaw(makeContext(scopes)) },
      global: {
        provide: { [hilosRouterKey as symbol]: makeRouter(scopes) },
      },
    })
    await nextTick()

    expect(wrapper.find('[data-id="language-head-tile"]').exists()).toBe(true)

    scope.data.set(LANGUAGE_CARD_DATA, [])
    await nextTick()

    expect(wrapper.find('[data-id="language-card-unavailable"]').text()).toBe(
      'Language details are no longer available.',
    )
    expect(wrapper.find('[data-id="language-head-tile"]').exists()).toBe(false)
    expect(wrapper.find('table').exists()).toBe(false)
  })
})

const mounted: VueWrapper[] = []
const releases: Array<() => void> = []
afterEach(() => {
  for (const view of mounted.splice(0)) view.unmount()
  for (const release of releases.splice(0)) release()
})

function deletionPage(viewer = false) {
  const scopes = new ScopeManager()
  scopes.session.data.set('adminViewMode', viewer)
  releases.push(bindAdminAccess(scopes))
  const scope = scopes.openPage(HilosPages.I18N_LANGUAGE_NAMES)
  scope.data.set(LANGUAGE_CARD_DATA, testCard)
  const context = makeContext(scopes)
  const route = createSignal<PageRouteMatch>({
    page: HilosPages.I18N_LANGUAGE_NAMES,
    params: { languageId: '46' },
    admin: true,
  })
  const router = { ...makeRouter(scopes), currentRoute: route }
  const wrapper = mount(HilosI18nLanguageNamesPage, {
    props: { context: markRaw(context) },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: router } },
  })
  mounted.push(wrapper)
  const controller = wrapper
    .getComponent(HilosI18nNamesTable)
    .props('controller')
  const slot = {
    inLanguageId: 47,
    nameId: 301,
    rowKey: '47',
    code: 'qw',
    nativeName: 'Writing',
    name: 'Original',
    corrections: [
      {
        localeId: 501,
        nameId: 401,
        countryId: 101,
        localeCode: 'qw-GB',
        countryCode: 'gb',
        countryName: 'UK',
        name: 'Correction',
      },
      {
        localeId: 502,
        nameId: 402,
        countryId: 102,
        localeCode: 'qw-US',
        countryCode: 'us',
        countryName: 'US',
        name: '',
      },
      {
        localeId: 503,
        nameId: null,
        countryId: 103,
        localeCode: 'qw-CA',
        countryCode: 'ca',
        countryName: 'Canada',
        name: null,
      },
    ],
  }
  controller.ingestWindow(
    [
      { rowKey: '47', slots: { language: slot } },
      {
        rowKey: '13',
        slots: {
          language: {
            inLanguageId: 13,
            nameId: null,
            rowKey: '13',
            code: 'fr',
            nativeName: 'French',
            name: null,
            corrections: [],
          },
        },
      },
      {
        rowKey: '15',
        slots: {
          language: {
            inLanguageId: 15,
            nameId: 301,
            rowKey: '15',
            code: 'es',
            nativeName: 'Spanish',
            name: '',
            corrections: [],
          },
        },
      },
    ],
    3,
    true,
    null,
    null,
    100,
  )
  const modal = () => wrapper.getComponent(HilosI18nLanguageNameDelete)
  return { wrapper, scope, context, route, controller, slot, modal }
}

async function settlePage(): Promise<void> {
  await nextTick()
  await nextTick()
  await nextTick()
}

describe('language name deletion from the page', () => {
  it('owns both slots, includes saved empty names, and omits absent values', async () => {
    const s = deletionPage()
    s.controller.expandRow('47', true)
    await settlePage()
    for (const key of ['qw', 'qw-GB', 'qw-US', 'es']) {
      expect(
        s.wrapper.find(`tr [data-id="i18n-names-delete-${key}"]`).exists(),
      ).toBe(true)
      expect(
        s.wrapper
          .find(
            `[data-id="hilos-table-cards"] [data-id="i18n-names-delete-${key}"]`,
          )
          .exists(),
      ).toBe(true)
    }
    for (const key of ['fr', 'qw-CA'])
      expect(
        s.wrapper.find(`[data-id="i18n-names-delete-${key}"]`).exists(),
      ).toBe(false)
    expect(
      s.wrapper
        .get('tr [data-id="i18n-names-delete-qw-US"]')
        .attributes('aria-label'),
    ).toBe('Remove locale correction qw-US')
  })

  it('opens on the fresh focused row at once, holds it against a live edit, and releases on close', async () => {
    const s = deletionPage()
    await settlePage()
    const focus = vi.spyOn(s.controller, 'focusRow')
    const button = s.wrapper.get('tr [data-id="i18n-names-delete-qw"]')
    ;(button.element as HTMLButtonElement).click()
    expect(focus).toHaveBeenCalledWith('47')
    expect(s.modal().props('remove').openState.get()).toBe(true)
    await settlePage()
    expect(s.modal().props('remove').target.get()).toMatchObject({
      inLanguageId: 47,
      nameId: 301,
      languageId: 46,
      languageCode: 'qx',
      inLanguageCode: 'qw',
      expectedName: 'Original',
      kind: 'base',
    })
    s.controller.ingestDelta({
      kind: 'row_updated',
      rowKey: '47',
      row: { rowKey: '47', slots: { language: { ...s.slot, name: 'Newer' } } },
    })
    await settlePage()
    expect(s.modal().props('remove').target.get()?.expectedName).toBe(
      'Original',
    )
    expect(s.modal().props('remove').live.get()?.name).toBe('Newer')
    expect(
      document.querySelector('[data-id="i18n-language-name-delete-notice"]')
        ?.textContent,
    ).toContain(HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.changed)
    expect(
      document.querySelector<HTMLButtonElement>(
        '[data-id="i18n-language-name-delete-confirm"]',
      )?.disabled,
    ).toBe(true)
    document
      .querySelector<HTMLButtonElement>(
        '[data-id="i18n-language-name-delete-cancel"]',
      )!
      .click()
    await settlePage()
    expect(s.controller.focusedRow.get()).toBeUndefined()
    expect(s.context.connection.sendTableRowFocus).toHaveBeenLastCalledWith(
      HilosPages.I18N_LANGUAGE_NAMES,
      'hilosI18nLanguageNames',
      '',
    )
    await button.trigger('click')
    await settlePage()
    expect(s.modal().props('remove').target.get()?.expectedName).toBe('Newer')
    expect(
      document.querySelector<HTMLButtonElement>(
        '[data-id="i18n-language-name-delete-confirm"]',
      )?.disabled,
    ).toBe(false)
    s.wrapper.unmount()
    mounted.splice(mounted.indexOf(s.wrapper), 1)
    expect(s.controller.focusedRow.get()).toBeUndefined()
  })

  it('takes the empty correction from the fresh focused row', async () => {
    const s = deletionPage()
    s.controller.expandRow('47', true)
    await settlePage()
    await s.wrapper
      .get('tr [data-id="i18n-names-delete-qw-US"]')
      .trigger('click')
    await settlePage()
    expect(s.modal().props('remove').target.get()).toMatchObject({
      kind: 'override',
      localeId: 502,
      nameId: 402,
      localeCode: 'qw-US',
      expectedName: '',
    })
  })

  it.each([false, true])(
    'closes on a route change, including while focus is pending (%s)',
    async (pending) => {
      const s = deletionPage()
      await settlePage()
      ;(
        s.wrapper.get('tr [data-id="i18n-names-delete-qw"]')
          .element as HTMLButtonElement
      ).click()
      if (!pending) {
        await settlePage()
        expect(s.modal().props('remove').openState.get()).toBe(true)
      }
      s.route.set({
        page: HilosPages.I18N_LANGUAGE_NAMES,
        params: { languageId: '11' },
        admin: true,
      })
      await settlePage()
      expect(s.modal().props('remove').openState.get()).toBe(false)
      expect(s.controller.focusedRow.get()).toBeUndefined()
    },
  )

  it('keeps the explanation when the subject card disappears', async () => {
    const s = deletionPage()
    await settlePage()
    await s.wrapper.get('tr [data-id="i18n-names-delete-qw"]').trigger('click')
    await settlePage()
    s.scope.data.set(LANGUAGE_CARD_DATA, [])
    await settlePage()
    expect(s.wrapper.findComponent(HilosI18nNamesTable).exists()).toBe(false)
    expect(s.modal().props('remove').openState.get()).toBe(true)
    expect(
      document.querySelector('[data-id="i18n-language-name-delete-notice"]')
        ?.textContent,
    ).toContain('The name no longer exists.')
    expect(
      document.querySelector<HTMLButtonElement>(
        '[data-id="i18n-language-name-delete-confirm"]',
      )?.disabled,
    ).toBe(true)
  })

  it('disables every trash for the viewer through the admin shell', async () => {
    const s = deletionPage(true)
    s.controller.expandRow('47', true)
    await settlePage()
    for (const button of s.wrapper.findAll('[data-id^="i18n-names-delete-"]')) {
      expect((button.element as HTMLButtonElement).disabled).toBe(true)
      expect(button.attributes('aria-describedby')).toBeTruthy()
    }
    expect(s.modal().props('remove').openState.get()).toBe(false)
  })
})

describe('language name add/edit from the page', () => {
  it('draws plus/pencil by null in both base and correction slots, preserving the trash', async () => {
    const s = deletionPage()
    s.controller.expandRow('47', true)
    await settlePage()
    for (const surface of ['table', '[data-id="hilos-table-cards"]']) {
      for (const suffix of [
        'edit-qw',
        'edit-es',
        'add-fr',
        'locale-edit-qw-GB',
        'locale-edit-qw-US',
        'locale-add-qw-CA',
      ]) {
        expect(
          s.wrapper
            .find(`${surface} [data-id="i18n-language-name-${suffix}"]`)
            .exists(),
        ).toBe(true)
        expect(
          s.wrapper
            .get(`${surface} [data-id="i18n-language-name-${suffix}"]`)
            .classes(),
        ).toContain(
          suffix.includes('add-') ? 'btn-primary' : 'btn-outline-primary',
        )
      }
      for (const key of ['qw', 'es', 'qw-GB', 'qw-US']) {
        expect(
          s.wrapper
            .find(`${surface} [data-id="i18n-names-delete-${key}"]`)
            .exists(),
        ).toBe(true)
      }
    }
    expect(
      s.wrapper
        .get('tr [data-id="i18n-language-name-edit-qw"]')
        .attributes('aria-label'),
    ).toBe('Edit name · Test language in Writing')
    expect(
      s.wrapper
        .get('tr [data-id="i18n-language-name-locale-add-qw-CA"]')
        .attributes('aria-label'),
    ).toBe('Add locale correction · Test language in Writing · qw-CA')
    // Live occupancy changes the opener's tone, including a saved empty value.
    s.controller.ingestDelta({
      kind: 'row_updated',
      rowKey: '47',
      row: {
        rowKey: '47',
        slots: {
          language: { ...s.slot, name: null, nameId: null, corrections: [] },
        },
      },
    })
    await settlePage()
    for (const surface of ['table', '[data-id="hilos-table-cards"]']) {
      expect(
        s.wrapper
          .get(`${surface} [data-id="i18n-language-name-add-qw"]`)
          .classes(),
      ).toContain('btn-primary')
    }
    s.controller.ingestDelta({
      kind: 'row_updated',
      rowKey: '47',
      row: {
        rowKey: '47',
        slots: {
          language: {
            ...s.slot,
            name: '',
            corrections: s.slot.corrections.map((correction) => ({
              ...correction,
              name: '',
              nameId: 450,
            })),
          },
        },
      },
    })
    s.controller.expandRow('47', true)
    await settlePage()
    for (const surface of ['table', '[data-id="hilos-table-cards"]']) {
      expect(
        s.wrapper
          .get(`${surface} [data-id="i18n-language-name-edit-qw"]`)
          .classes(),
      ).toContain('btn-outline-primary')
      expect(
        s.wrapper
          .get(`${surface} [data-id="i18n-language-name-locale-edit-qw-CA"]`)
          .classes(),
      ).toContain('btn-outline-primary')
    }
    // One actions column, the inherited HIL-1490 slots.
    expect(
      s.wrapper.findAll('th').filter((cell) => cell.text() === 'Actions'),
    ).toHaveLength(1)
  })

  it('opens corrections under an empty base and takes their parent focus', async () => {
    const s = deletionPage()
    s.controller.ingestDelta({
      kind: 'row_updated',
      rowKey: '47',
      row: { rowKey: '47', slots: { language: { ...s.slot, name: '' } } },
    })
    s.controller.expandRow('47', true)
    await settlePage()
    await s.wrapper
      .get('tr [data-id="i18n-language-name-locale-add-qw-CA"]')
      .trigger('click')
    await settlePage()
    const window = s.wrapper
      .getComponent(HilosI18nLanguageNameWindow)
      .props('window')
    expect(window.mode.get()).toBe('add')
    expect(window.target.get()).toMatchObject({
      inLanguageCode: 'qw',
      localeCode: 'qw-CA',
    })
    expect(s.controller.focusedRow.get()?.name).toBe('')
  })

  it('keeps both components mounted while switching their shared focus', async () => {
    const s = deletionPage()
    await settlePage()
    const component = s.wrapper.getComponent(HilosI18nLanguageNameWindow)
    const window = component.props('window')
    const deletion = s.modal().vm.$
    await s.wrapper.get('tr [data-id="i18n-names-delete-qw"]').trigger('click')
    await settlePage()
    expect(s.modal().props('remove').openState.get()).toBe(true)
    await s.wrapper
      .get('tr [data-id="i18n-language-name-edit-es"]')
      .trigger('click')
    await settlePage()
    expect(s.modal().props('remove').openState.get()).toBe(false)
    expect(window.opened.get()).toBe(true)
    expect(s.controller.focusedRow.get()?.code).toBe('es')
    expect(s.modal().vm.$).toBe(deletion)
    await s.wrapper.get('tr [data-id="i18n-names-delete-qw"]').trigger('click')
    await settlePage()
    expect(window.opened.get()).toBe(false)
    expect(s.modal().props('remove').openState.get()).toBe(true)
    expect(s.controller.focusedRow.get()?.code).toBe('qw')
    expect(s.wrapper.getComponent(HilosI18nLanguageNameWindow).vm.$).toBe(
      component.vm.$,
    )
  })

  it('cancels a pending delete opening without releasing the newly opened edit', async () => {
    const s = deletionPage()
    await settlePage()
    ;(
      s.wrapper.get('tr [data-id="i18n-names-delete-qw"]')
        .element as HTMLButtonElement
    ).click()
    ;(
      s.wrapper.get('tr [data-id="i18n-language-name-edit-es"]')
        .element as HTMLButtonElement
    ).click()
    await settlePage()
    expect(s.modal().props('remove').openState.get()).toBe(false)
    expect(
      s.wrapper
        .getComponent(HilosI18nLanguageNameWindow)
        .props('window')
        .opened.get(),
    ).toBe(true)
    expect(s.controller.focusedRow.get()?.code).toBe('es')
  })

  it('keeps a draft when card=null, then releases it on a route change and on unmount', async () => {
    const s = deletionPage()
    await settlePage()
    await s.wrapper
      .get('tr [data-id="i18n-language-name-edit-qw"]')
      .trigger('click')
    const window = s.wrapper
      .getComponent(HilosI18nLanguageNameWindow)
      .props('window')
    window.patchForm({ name: 'Copy me' })
    s.scope.data.set(LANGUAGE_CARD_DATA, null)
    await settlePage()
    expect(window.opened.get()).toBe(true)
    expect(window.form.get().name).toBe('Copy me')
    expect(window.saveLabel.get()).toBe('Deleted')
    expect(
      document.querySelector<HTMLInputElement>(
        '[data-id="i18n-language-name-input"]',
      )?.disabled,
    ).toBe(false)
    s.route.set({
      page: HilosPages.I18N_LANGUAGE_NAMES,
      params: { languageId: '48' },
      admin: true,
    })
    await settlePage()
    expect(window.opened.get()).toBe(false)
    expect(s.controller.focusedRow.get()).toBeUndefined()
    s.scope.data.set(LANGUAGE_CARD_DATA, {
      ...testCard,
      languageId: 48,
      code: 'qz',
    })
    s.controller.ingestWindow(
      [{ rowKey: '47', slots: { language: s.slot } }],
      1,
      true,
      null,
      null,
      100,
    )
    await settlePage()
    await s.wrapper
      .get('tr [data-id="i18n-language-name-edit-qw"]')
      .trigger('click')
    expect(window.target.get()?.languageCode).toBe('qz')
    expect(s.controller.focusedRow.get()?.code).toBe('qw')
    s.wrapper.unmount()
    mounted.splice(mounted.indexOf(s.wrapper), 1)
    expect(window.opened.get()).toBe(false)
    expect(s.controller.focusedRow.get()).toBeUndefined()
  })

  it('lets the viewer open a form through either slot while its submit stays locked', async () => {
    const s = deletionPage(true)
    s.controller.expandRow('47', true)
    await settlePage()
    for (const suffix of [
      'add-fr',
      'edit-es',
      'locale-add-qw-CA',
      'locale-edit-qw-US',
    ]) {
      const button = s.wrapper.get(
        `tr [data-id="i18n-language-name-${suffix}"]`,
      )
      expect((button.element as HTMLButtonElement).disabled).toBe(false)
      await button.trigger('click')
      await settlePage()
      const window = s.wrapper
        .getComponent(HilosI18nLanguageNameWindow)
        .props('window')
      window.patchForm({ name: 'Viewer draft' })
      await settlePage()
      const submit = document.querySelector<HTMLButtonElement>(
        '[data-id="i18n-language-name-submit"]',
      )!
      expect(submit.disabled).toBe(true)
      expect(submit.getAttribute('aria-describedby')).toBeTruthy()
      window.close()
      await settlePage()
    }
  })
})
