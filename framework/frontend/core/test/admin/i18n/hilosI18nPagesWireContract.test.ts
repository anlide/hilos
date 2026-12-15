import { assert, describe, expect, it, vi } from 'vitest'

import {
  BUILT_IN_CATALOG_DATA,
  BUILT_IN_COUNTRY_CODES_DATA,
  BUILT_IN_LANGUAGES_DATA,
  COUNTRY_CARD_DATA,
  createHilosI18nBuiltInCatalog,
  createHilosI18nBuiltInCountryCodes,
  createHilosI18nBuiltInLanguages,
  createHilosI18nCountriesTable,
  createHilosI18nCountryCard,
  createHilosI18nLanguageCard,
  createHilosI18nLanguageLocalesTable,
  createHilosI18nLanguagesTable,
  createHilosI18nLocaleTemplates,
  createHilosI18nNamesTable,
  createHilosI18nOverview,
  HILOS_I18N_COUNTRIES_TABLE,
  HILOS_I18N_COUNTRY_NAMES,
  HILOS_I18N_COUNTRY_NAMES_TABLE,
  HILOS_I18N_LANGUAGE_LOCALES_TABLE,
  HILOS_I18N_LANGUAGE_NAMES,
  LANGUAGE_CARD_DATA,
  LOCALE_TEMPLATES_DATA,
  type HilosI18nCountryContext,
} from '../../../src/admin/i18n/index.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { SIGNAL_TYPE_PAGE_SUBSCRIBE } from '../../../src/protocol/constants.js'
import { createAppPageRouter } from '../../../src/routing/appPageRouter.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { computedSignal } from '../../../src/state/signal.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

function withPageAnswer(
  example: WireContractCase,
  path: string,
  check?: (
    context: HilosI18nCountryContext,
    data: WireJsonObject,
    payload: WireJsonObject,
    socket: Socket,
  ) => void,
  languageTable?: string,
): void {
  const route = createAppPageRouter({}).match(path)
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)
  const answer = example.frame.data as WireJsonObject
  const payload = answer.payload as WireJsonObject
  const data = payload.data as WireJsonObject

  try {
    assert(route.page !== null)
    expect(route.page).toBe(answer.page)
    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    if (languageTable) {
      connection.registerTableWindow(languageTable, {
        descriptor: () => ({
          filter: { language: Number(route.params.languageId) },
          limit: 100,
          sort: null,
          anchor: null,
          anchorDirection: 'after',
          pageIndex: null,
        }),
      })
    }
    const scope = pages.subscribe(route.page, route.params)
    expect(JSON.parse(socket.send.mock.calls.at(-1)![0])).toMatchObject({
      type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
      page: route.page,
      params: route.params,
      ...(languageTable && {
        tableWindows: { [languageTable]: { filter: { language: 20 } } },
      }),
    })
    expect(pages.pageLoading.get()).toBe(true)
    socket.emit('message', { data: example.text })

    expect(pages.pageLoading.get()).toBe(false)
    expect(pages.pageError.get()).toBeNull()
    expect(scopes.page()).toBe(scope)
    expect(scope.key).toBe(route.page)
    expect(pageIdentity(scopes).get()).toStrictEqual({
      label: data.pageLabel,
      lead: data.pageLead,
      breadcrumb: data.pageBreadcrumb,
      children: data.pageChildren,
      pageHeadOwner: { ...(data.pageHeadOwner as WireJsonObject), icon: null },
      pageTabs: data.pageTabs,
    })
    check?.(
      { connection, scopes, actions: new ActionLifecycle(connection) },
      data,
      payload,
      socket,
    )
  } finally {
    pages.unsubscribe()
    connection.close()
  }
}

describe('I18n page wire contracts', () => {
  it.each([
    ['page/hilos_i18n_actions.json', '/hilos/i18n/actions'],
    ['page/hilos_i18n_emails.json', '/hilos/i18n/emails'],
    ['page/hilos_i18n_entities.json', '/hilos/i18n/entities'],
    ['page/hilos_i18n_groups.json', '/hilos/i18n/groups'],
    ['page/hilos_i18n_ui_pages.json', '/hilos/i18n/ui-pages'],
    ['page/hilos_i18n_action.json', '/hilos/i18n/action/publish'],
    ['page/hilos_i18n_group.json', '/hilos/i18n/group/navigation'],
    ['page/hilos_i18n_ui_page.json', '/hilos/i18n/ui-page/profile'],
    [
      'page/hilos_i18n_translate_action_error.json',
      '/hilos/i18n/translate/action/publish/error/missing-title',
    ],
    [
      'page/hilos_i18n_translate_email.json',
      '/hilos/i18n/translate/email/welcome',
    ],
    [
      'page/hilos_i18n_translate_entity.json',
      '/hilos/i18n/translate/entity/article',
    ],
    [
      'page/hilos_i18n_translate_group.json',
      '/hilos/i18n/translate/group/navigation',
    ],
    [
      'page/hilos_i18n_translate_group_item.json',
      '/hilos/i18n/translate/group/navigation/item/back',
    ],
    [
      'page/hilos_i18n_translate_ui_page.json',
      '/hilos/i18n/translate/ui-page/profile',
    ],
    [
      'page/hilos_i18n_translate_ui_page_item.json',
      '/hilos/i18n/translate/ui-page/profile/item/title',
    ],
  ])('applies the catalog identity for %s', async (sample, path) => {
    await readWireContract(sample).prove({
      admin: (example) => withPageAnswer(example, path),
    })
  })

  it('applies the installation overview', async () => {
    await readWireContract('page/hilos_i18n.json').prove({
      admin: (example) =>
        withPageAnswer(example, '/hilos/i18n', (context) => {
          expect(createHilosI18nOverview(context).get()).toStrictEqual({
            languages: {
              enabledCount: 0,
              totalCount: 2,
              defaultLanguageCode: 'en',
              defaultLanguageName: 'English',
            },
            countries: {
              enabledCount: 0,
              totalCount: 1,
              builtInCount: 1,
              ownCount: 0,
            },
          })
        }),
    })
  })

  it('applies the built-in catalog and the installed languages window', async () => {
    await readWireContract('page/hilos_i18n_languages.json').prove({
      admin: (example) =>
        withPageAnswer(example, '/hilos/i18n/languages', (context, data) => {
          expect(createHilosI18nBuiltInCatalog(context).get()).toStrictEqual({
            languageCount: 50,
            countryCount: 51,
          })
          expect(createHilosI18nBuiltInLanguages(context).get()).toStrictEqual(
            data[BUILT_IN_LANGUAGES_DATA],
          )
          const table = createHilosI18nLanguagesTable(context, {
            openAdd: vi.fn(),
          })
          try {
            table.start()
            expect(
              table.controller.rows.get().map(({ row }) => row),
            ).toMatchObject([
              {
                rowKey: '19',
                languageId: 19,
                code: 'en',
                nativeName: 'English',
                isDefault: true,
              },
              {
                rowKey: '20',
                languageId: 20,
                code: 'qx',
                nativeName: 'Subject',
                rtl: true,
                deleteReason: 'locales',
              },
            ])
            expect(table.controller.frame.footer.get()).toMatchObject({
              totalCount: 2,
              totalExact: true,
            })
          } finally {
            table.dispose()
          }
        }),
    })
  })

  it('applies the summary of the language addressed by the route', async () => {
    await readWireContract('page/hilos_i18n_language.json').prove({
      admin: (example) =>
        withPageAnswer(example, '/hilos/i18n/language/20', (context, data) => {
          const card = createHilosI18nLanguageCard(context).get()
          expect(card).toStrictEqual(data[LANGUAGE_CARD_DATA])
          expect(card).toMatchObject({
            languageId: 20,
            code: 'qx',
            nativeName: 'Subject',
            summary: { nameCount: 1, localeCount: 1, deleteReason: 'locales' },
          })
        }),
    })
  })

  it('applies the language names window and its locale correction', async () => {
    await readWireContract('page/hilos_i18n_language_names.json').prove({
      admin: (example) =>
        withPageAnswer(
          example,
          '/hilos/i18n/language/20/names',
          (context, data) => {
            const card = createHilosI18nLanguageCard(context)
            expect(card.get()).toStrictEqual(data[LANGUAGE_CARD_DATA])
            const table = createHilosI18nNamesTable(
              context,
              HILOS_I18N_LANGUAGE_NAMES,
              computedSignal(() => card.get()?.languageId ?? null),
            )
            try {
              table.start()
              expect(table.controller.filter.get()).toStrictEqual({
                language: 20,
              })
              expect(
                table.controller.rows.get().map(({ row }) => row),
              ).toMatchObject([
                {
                  rowKey: '19',
                  inLanguageId: 19,
                  nameId: 301,
                  name: 'Sample language',
                  corrections: [
                    {
                      localeId: 501,
                      localeCode: 'en-GB',
                      nameId: 302,
                      name: 'British name',
                    },
                  ],
                },
              ])
            } finally {
              table.dispose()
            }
          },
          HILOS_I18N_LANGUAGE_NAMES.tableKey,
        ),
    })
  })

  it('applies the language locales window and its format templates', async () => {
    await readWireContract('page/hilos_i18n_language_locales.json').prove({
      admin: (example) =>
        withPageAnswer(
          example,
          '/hilos/i18n/language/20/locales',
          (context, data) => {
            const card = createHilosI18nLanguageCard(context)
            expect(card.get()).toStrictEqual(data[LANGUAGE_CARD_DATA])
            expect(createHilosI18nLocaleTemplates(context).get()).toStrictEqual(
              data[LOCALE_TEMPLATES_DATA],
            )
            const table = createHilosI18nLanguageLocalesTable(
              context,
              computedSignal(() => card.get()?.languageId ?? null),
            )
            try {
              table.start()
              expect(table.controller.filter.get()).toStrictEqual({
                language: 20,
              })
              expect(
                table.controller.rows.get().map(({ row }) => row),
              ).toMatchObject([
                {
                  rowKey: '20:null',
                  languageId: 20,
                  countryId: null,
                  localeId: null,
                  formats: null,
                },
                {
                  rowKey: '20:101',
                  languageId: 20,
                  countryId: 101,
                  localeId: 502,
                  localeCode: 'qx-GB',
                  formats: { date: 'DD.MM.YYYY', firstWeekday: 1 },
                },
              ])
            } finally {
              table.dispose()
            }
          },
          HILOS_I18N_LANGUAGE_LOCALES_TABLE,
        ),
    })
  })

  it('applies the country catalog and the countries window', async () => {
    await readWireContract('page/hilos_i18n_countries.json').prove({
      admin: (example) =>
        withPageAnswer(
          example,
          '/hilos/i18n/countries',
          (context, data, payload) => {
            expect(createHilosI18nBuiltInCatalog(context).get()).toStrictEqual(
              data[BUILT_IN_CATALOG_DATA],
            )
            expect(
              createHilosI18nBuiltInCountryCodes(context).get(),
            ).toStrictEqual(data[BUILT_IN_COUNTRY_CODES_DATA])

            const windows = payload.windows as WireJsonObject
            const window = windows[HILOS_I18N_COUNTRIES_TABLE] as WireJsonObject
            const rows = window.rows as WireJsonObject[]
            const table = createHilosI18nCountriesTable(context, {
              openAdd: vi.fn(),
            })
            // This one-row set has no neighbouring page. Observe the edges applied by the real controller.
            const applied = vi.spyOn(table.controller, 'ingestWindow')
            try {
              table.start()
              expect(
                table.controller.rows
                  .get()
                  .map(({ rowKey, row }) => ({ rowKey, row })),
              ).toStrictEqual(
                rows.map(({ rowKey, slots }) => ({
                  rowKey,
                  row: (slots as WireJsonObject).country,
                })),
              )
              expect(applied).toHaveBeenCalledOnce()
              const [, , , firstAnchor, lastAnchor] = applied.mock.calls[0]!
              expect(firstAnchor).toStrictEqual(window.firstAnchor)
              expect(lastAnchor).toStrictEqual(window.lastAnchor)
              expect(table.controller.frame.footer.get()).toMatchObject({
                totalCount: window.totalCount,
                totalExact: window.totalExact,
              })
              expect(table.controller.rowsBefore.get()).toBe(window.rowsBefore)
              expect(table.controller.descriptor(true)).toMatchObject({
                limit: window.limit,
                sort: window.sort,
                filter: window.filter,
              })
            } finally {
              table.dispose()
            }
          },
        ),
    })
  })

  it('opens the country card addressed by the route', async () => {
    await readWireContract('page/hilos_i18n_country.json').prove({
      admin: (example) =>
        withPageAnswer(example, '/hilos/i18n/country/141', (context, data) => {
          const card = createHilosI18nCountryCard(context).get()
          expect(card).toStrictEqual(data[COUNTRY_CARD_DATA])
          expect(card?.countryId).toBe(141)
        }),
    })
  })

  it('opens the names tab and binds its window to the country', async () => {
    await readWireContract('page/hilos_i18n_country_names.json').prove({
      admin: (example) =>
        withPageAnswer(
          example,
          '/hilos/i18n/country/141/names',
          (context, data, payload, socket) => {
            const card = createHilosI18nCountryCard(context)
            expect(card.get()).toStrictEqual(data[COUNTRY_CARD_DATA])
            const windows = payload.windows as WireJsonObject
            const window = windows[
              HILOS_I18N_COUNTRY_NAMES_TABLE
            ] as WireJsonObject
            const table = createHilosI18nNamesTable(
              context,
              HILOS_I18N_COUNTRY_NAMES,
              computedSignal(() => card.get()?.countryId ?? null),
            )
            try {
              socket.send.mockClear()
              table.start()
              // The cold window teaches the size. The mounted tab requests its country filter.
              expect(table.controller.descriptor(true)).toMatchObject({
                limit: window.limit,
                filter: { [HILOS_I18N_COUNTRY_NAMES.filterKey]: 141 },
              })
              const sent = socket.send.mock.calls.map(([text]) =>
                JSON.parse(text),
              )
              expect(sent).toContainEqual(
                expect.objectContaining({
                  type: 'table_viewport',
                  page: 'hilos_i18n_country_names',
                  tableKey: HILOS_I18N_COUNTRY_NAMES_TABLE,
                  filter: { country: 141 },
                }),
              )
              expect(table.controller.rows.get()).toStrictEqual(window.rows)
            } finally {
              table.dispose()
            }
          },
        ),
    })
  })
})
