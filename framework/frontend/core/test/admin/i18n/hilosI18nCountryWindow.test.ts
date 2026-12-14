import { describe, expect, it, vi } from 'vitest'

import {
  createHilosI18nCountryWindow,
  createHilosI18nCountryCardWindow,
  createHilosI18nCountryRowWindow,
  hilosI18nCountryEditableFromCard,
  hilosI18nCountryEditableFromRow,
  hilosI18nCountryLocaleOptions,
  hilosI18nCountrySuggestedLocale,
  hilosI18nCountryWindowMode,
  type HilosI18nCountryEditable,
  type HilosI18nCountryEditFields,
} from '../../../src/admin/i18n/hilosI18nCountryWindow.js'
import {
  type HilosI18nCountryCard,
  type HilosI18nCountryContext,
} from '../../../src/admin/i18n/hilosI18nCountry.js'
import { type HilosI18nCountryRow } from '../../../src/admin/i18n/hilosI18nCountries.js'
import {
  type ActionHandle,
  type ActionLifecycle,
} from '../../../src/connection/actionLifecycle.js'
import { hilosSignalRowEditSource } from '../../../src/conflict/rowEditSession.js'
import { createSignal } from '../../../src/state/signal.js'
import { type TableViewportController } from '../../../src/table/TableViewportController.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import {
  countryActionProofs,
  submitCountryForm,
} from './countryActionWireContract.js'

const country: HilosI18nCountryEditable = {
  countryId: 140,
  code: 'ie',
  name: 'Ireland',
  currencySymbol: '€',
  currencyCode: 'EUR',
  defaultLocaleId: null,
  defaultLocaleCode: null,
  enabled: false,
  isOwn: false,
  locales: [
    { localeId: 46140, code: 'ga-IE', enabled: true },
    { localeId: 11140, code: 'en-IE', enabled: false },
  ],
  catalogDefaultLocaleCode: 'en-IE',
}

function harness(overrides: Partial<HilosI18nCountryEditable> = {}) {
  const source = createSignal<HilosI18nCountryEditable | undefined>({
    ...country,
    ...overrides,
  })
  const send = vi.fn<
    (
      draft: HilosI18nCountryEditFields,
      row: HilosI18nCountryEditable,
    ) => ActionHandle
  >(() => ({}) as ActionHandle)
  const window = createHilosI18nCountryWindow(
    hilosSignalRowEditSource(source),
    send,
  )
  window.start()
  window.open('edit')
  return { source, send, window }
}

function card(row = country): HilosI18nCountryCard {
  return {
    countryId: row.countryId,
    code: row.code,
    currencySymbol: row.currencySymbol,
    currencyCode: row.currencyCode,
    enabled: row.enabled,
    summary: {
      name: row.name,
      isOwn: row.isOwn,
      defaultLocaleId: row.defaultLocaleId,
      defaultLocaleCode: null,
      defaultLocale: 'missing',
      localeCount: row.locales.length,
      nameCount: 1,
      locales: [...row.locales],
      catalogDefaultLocaleCode: row.catalogDefaultLocaleCode,
      canDelete: false,
      deleteReason: 'known',
    },
  }
}

function row(): HilosI18nCountryRow {
  return {
    ...country,
    rowKey: '140',
    defaultLocaleCode: null,
    canDelete: false,
    deleteReason: 'known',
    deleteDisabledReason: null,
  }
}

describe('country window', () => {
  it('parses only a decimal locale ID at the select boundary', () => {
    const h = harness()
    for (const invalid of ['en-IE', '0', '-1', '1.5', ' 11140', '011140']) {
      h.window.setDefaultLocale(invalid)
      expect(h.window.form.get().defaultLocaleId).toBe(11140)
    }
    h.window.setDefaultLocale('46140')
    expect(h.window.form.get().defaultLocaleId).toBe(46140)
    h.window.setDefaultLocale('')
    expect(h.window.form.get().defaultLocaleId).toBeNull()
    h.window.dispose()
  })

  it('keeps a selected locale ID when the same code is recreated', async () => {
    const h = harness()
    h.source.set({
      ...country,
      locales: [{ localeId: 999, code: 'en-IE', enabled: false }],
    })
    expect(h.window.form.get().defaultLocaleId).toBe(11140)
    expect(h.window.options.get()).toEqual([
      { value: '999', label: 'en-IE — switched off' },
      { value: '11140', label: 'en-IE — no longer exists' },
      { value: '', label: 'Not chosen' },
    ])
    await h.window.save(async () => false)
    expect(h.send.mock.calls[0]?.[0]).toMatchObject({ defaultLocaleId: 11140 })
    h.window.setDefaultLocale('999')
    await h.window.save(async () => true)
    expect(h.send.mock.calls[1]?.[0]).toMatchObject({ defaultLocaleId: 999 })
    h.window.dispose()
  })

  it('blocks a card draft when its country ID changes under the same code', async () => {
    const dispatch = vi.fn(() => ({}) as ActionHandle)
    const context = {
      actions: { dispatch },
    } as unknown as HilosI18nCountryContext
    const source = createSignal<HilosI18nCountryCard | null>(card())
    const window = createHilosI18nCountryCardWindow(source, context)
    window.start()
    window.open('edit')
    window.setSymbol('draft')
    source.set({ ...card(), countryId: country.countryId + 1 })
    expect(window.state.get().gone).toBe(true)
    expect(window.form.get().currencySymbol).toBe('draft')
    expect(window.canSave.get()).toBe(false)
    await window.save(async () => true)
    expect(dispatch).not.toHaveBeenCalled()
    window.dispose()
  })

  it('projects the card and table onto the same country', () => {
    expect(hilosI18nCountryEditableFromCard(card())).toEqual(country)
    expect(hilosI18nCountryEditableFromRow(row())).toEqual(country)
  })

  it('chooses the current mode and freezes the opening label', () => {
    expect(hilosI18nCountryWindowMode(country)).toBe('edit')
    expect(hilosI18nCountryWindowMode({ ...country, enabled: true })).toBe(
      'view',
    )
    const h = harness()
    expect(h.window.title.get()).toBe('Edit country · Ireland')
    h.source.set({ ...country, name: 'Changed' })
    expect(h.window.title.get()).toBe('Edit country · Ireland')
    h.window.close()
    h.source.set({ ...country, name: null })
    h.window.open('edit')
    expect(h.window.title.get()).toBe('Edit country · IE')
    h.window.dispose()
  })

  it.each([
    [{}, 11140],
    [{ defaultLocaleId: 46140 }, null],
    [{ catalogDefaultLocaleCode: null }, null],
    [{ locales: [] }, null],
    [{ locales: [{ localeId: 11140, code: 'en-IE', enabled: true }] }, 11140],
    [{ locales: [{ localeId: 11140, code: 'en-IE', enabled: false }] }, 11140],
  ] as const)(
    'suggests only an existing catalog locale without a chosen default: %j',
    (changes, expected) => {
      expect(hilosI18nCountrySuggestedLocale({ ...country, ...changes })).toBe(
        expected,
      )
    },
  )

  it('orders locales, annotates disabled and vanished values, and puts Not chosen last', () => {
    expect(
      hilosI18nCountryLocaleOptions(
        country,
        13140,
        new Map([[13140, 'fr-IE']]),
      ),
    ).toEqual([
      { value: '11140', label: 'en-IE — switched off' },
      { value: '46140', label: 'ga-IE' },
      { value: '13140', label: 'fr-IE — no longer exists' },
      { value: '', label: 'Not chosen' },
    ])
    expect(
      hilosI18nCountryLocaleOptions({ ...country, locales: [] }, null),
    ).toEqual([{ value: '', label: 'Not chosen' }])
  })

  it('makes a suggestion saveable without asking to discard it', () => {
    const h = harness()
    expect(h.window.form.get().defaultLocaleId).toBe(11140)
    expect(h.window.localeHint.get()).toBe(
      'Suggested by the built-in catalog — save to keep it.',
    )
    expect(h.window.canSave.get()).toBe(true)
    expect(h.window.touched.get()).toBe(false)
    h.window.setDefaultLocale('46140')
    expect(h.window.touched.get()).toBe(true)
    expect(h.window.localeHint.get()).toBe(
      "Only this country's locales. Not chosen — formats come from the language.",
    )
    h.window.setDefaultLocale('11140')
    expect(h.window.touched.get()).toBe(false)
    expect(h.window.localeHint.get()).not.toContain('Suggested')
    h.window.dispose()
  })

  it('explains an empty locale list and normalizes the empty selection', () => {
    const h = harness({ locales: [] })
    expect(h.window.localeHint.get()).toBe(
      "This country has no locales yet: add one on a language's Locales page.",
    )
    h.window.setDefaultLocale('')
    expect(h.window.form.get().defaultLocaleId).toBeNull()
    h.window.dispose()
  })

  it.each([
    [' ', false],
    ['123456789', false],
    ['😀😀😀😀😀😀😀😀', true],
    ['😀😀😀😀😀😀😀😀😀', false],
    [' € ', true],
  ])(
    'counts trimmed currency symbols by code points: %s',
    (symbol, expected) => {
      const h = harness()
      h.window.setSymbol(symbol)
      expect(h.window.canSave.get()).toBe(expected)
      h.window.dispose()
    },
  )

  it('normalizes currency code and waits for three uppercase Latin letters', () => {
    const h = harness()
    h.window.setCurrencyCode(' eu ')
    expect(h.window.form.get().currencyCode).toBe('EU')
    expect(h.window.canSave.get()).toBe(false)
    h.window.setCurrencyCode(' eur ')
    expect(h.window.form.get().currencyCode).toBe('EUR')
    expect(h.window.canSave.get()).toBe(true)
    h.window.setCurrencyCode('ЕUR')
    expect(h.window.canSave.get()).toBe(false)
    h.window.dispose()
  })

  it('closes an unchanged form without dispatching', async () => {
    const h = harness({ defaultLocaleId: 11140 })
    expect(h.window.canSave.get()).toBe(false)
    await h.window.save(vi.fn())
    expect(h.window.opened.get()).toBe(false)
    expect(h.send).not.toHaveBeenCalled()
    h.window.dispose()
  })

  it('holds the draft when switched on elsewhere and offers the frozen plate', () => {
    const h = harness()
    h.window.setSymbol('IE€')
    h.source.set({ ...country, enabled: true })
    expect(h.window.mode.get()).toBe('edit')
    expect(h.window.form.get().currencySymbol).toBe('IE€')
    expect(h.window.canSave.get()).toBe(false)
    expect(h.window.noticeText.get()).toBe('Switched on elsewhere just now.')
    expect(h.window.plate.get()).toMatchObject({
      tone: 'alert-warning',
      icon: 'bi-lock',
    })
    h.window.dispose()
  })

  it('keeps view mode after switching off, shows live values, and never prefills', () => {
    const h = harness({ enabled: true })
    expect(h.window.mode.get()).toBe('view')
    expect(h.window.title.get()).toBe('Country · Ireland')
    expect(h.window.form.get().defaultLocaleId).toBeNull()
    h.source.set({ ...country, currencySymbol: 'IE€' })
    expect(h.window.mode.get()).toBe('view')
    expect(h.window.form.get().currencySymbol).toBe('IE€')
    expect(h.window.noticeText.get()).toBe('Switched off elsewhere just now.')
    expect(h.window.canSave.get()).toBe(false)
    h.window.setSymbol('ignored')
    expect(h.window.touched.get()).toBe(false)
    h.source.set(undefined)
    expect(h.window.noticeText.get()).toBe('Deleted elsewhere')
    h.window.dispose()
  })

  it('merges server-only changes without marking personal input, and resolves same-field conflicts', () => {
    const h = harness({ defaultLocaleId: 11140 })
    h.source.set({
      ...country,
      defaultLocaleId: 11140,
      currencyCode: 'GBP',
    })
    expect(h.window.form.get().currencyCode).toBe('GBP')
    expect(h.window.touched.get()).toBe(false)
    h.window.setSymbol('mine')
    h.source.set({
      ...country,
      defaultLocaleId: 11140,
      currencyCode: 'GBP',
      currencySymbol: 'theirs',
    })
    expect(h.window.state.get().conflict).toBe(true)
    expect(h.window.noticeText.get()).toContain(
      'Currency symbol changed elsewhere to "theirs"',
    )
    expect(h.window.canSave.get()).toBe(false)
    h.window.keepMine()
    expect(h.window.form.get().currencySymbol).toBe('mine')
    expect(h.window.canSave.get()).toBe(true)
    h.source.set({
      ...country,
      defaultLocaleId: 11140,
      currencyCode: 'GBP',
      currencySymbol: 'new',
    })
    h.window.takeTheirs()
    expect(h.window.form.get().currencySymbol).toBe('new')
    expect(h.window.state.get().conflict).toBe(false)
    expect(h.window.canSave.get()).toBe(false)
    h.window.dispose()
  })

  it('updates locale options without replacing a deleted selection and sends that choice for refusal', async () => {
    const h = harness()
    h.source.set({
      ...country,
      locales: [{ localeId: 13140, code: 'fr-IE', enabled: true }],
    })
    expect(h.window.form.get().defaultLocaleId).toBe(11140)
    expect(h.window.options.get()).toEqual([
      { value: '13140', label: 'fr-IE' },
      { value: '11140', label: 'en-IE — no longer exists' },
      { value: '', label: 'Not chosen' },
    ])
    await h.window.save(async () => false)
    expect(h.send.mock.calls[0]?.[0]).toMatchObject({
      defaultLocaleId: 11140,
    })
    expect(h.window.opened.get()).toBe(true)
    h.window.dispose()
  })

  it('keeps extractable text after deletion and labels Save Deleted', async () => {
    const h = harness({ isOwn: true })
    expect(h.window.plate.get().rest).toContain('It is your own country')
    h.window.setSymbol('mine')
    h.source.set(undefined)
    expect(h.window.noticeText.get()).toBe(
      'Deleted elsewhere — your text stays to copy.',
    )
    expect(h.window.saveLabel.get()).toBe('Deleted')
    expect(h.window.canSave.get()).toBe(false)
    await h.window.save(async () => true)
    expect(h.send).not.toHaveBeenCalled()
    expect(h.window.form.get().currencySymbol).toBe('mine')
    h.window.dispose()
  })

  it('blocks duplicate saves and closing while busy and suppresses its own echo', async () => {
    const h = harness()
    let finish: (result: boolean) => void = () => {}
    const run = vi.fn(
      () =>
        new Promise<boolean>((resolve) => {
          finish = resolve
        }),
    )
    h.window.setSymbol(' IE€ ')
    const saved = h.window.save(run)
    expect(h.window.saving.get()).toBe(true)
    expect(h.send.mock.calls[0]?.[0]).toMatchObject({ currencySymbol: 'IE€' })
    h.window.close()
    expect(h.window.opened.get()).toBe(true)
    expect(h.window.open('view')).toBe(false)
    await h.window.save(run)
    expect(run).toHaveBeenCalledTimes(1)
    h.source.set({
      ...country,
      currencySymbol: 'IE€',
      defaultLocaleId: 11140,
    })
    expect(h.window.noticeKind.get()).toBeNull()
    expect(h.window.noticeText.get()).toBe('')
    finish(true)
    await saved
    expect(h.window.opened.get()).toBe(false)
    h.window.dispose()
  })

  it('stays fit to save through its own save in flight, until switched on elsewhere', async () => {
    const h = harness()
    let finish: (result: boolean) => void = () => {}
    h.window.setSymbol('IE€')
    expect(h.window.saveAvailable.get()).toBe(true)
    expect(h.window.canSave.get()).toBe(true)
    const saved = h.window.save(
      () =>
        new Promise<boolean>((resolve) => {
          finish = resolve
        }),
    )
    expect(h.window.saving.get()).toBe(true)
    expect(h.window.canSave.get()).toBe(false)
    expect(h.window.saveAvailable.get()).toBe(true)
    h.source.set({ ...country, enabled: true })
    expect(h.window.saveAvailable.get()).toBe(false)
    finish(false)
    await saved
    expect(h.window.saveAvailable.get()).toBe(false)
    expect(h.window.canSave.get()).toBe(false)
    h.window.dispose()
  })

  it('uses a distinct tracked action for each door with the same trimmed payload', async () => {
    const dispatch = vi.fn(() => ({}) as ActionHandle)
    const context = {
      actions: { dispatch } as unknown as ActionLifecycle,
    } as HilosI18nCountryContext
    const signal = createSignal<HilosI18nCountryCard | null>(card())
    const cardWindow = createHilosI18nCountryCardWindow(signal, context)
    const focused = createSignal<HilosI18nCountryRow | undefined>(undefined)
    const releaseFocus = vi.fn(() => focused.set(undefined))
    const controller = {
      focusedRow: focused,
      focusRow: () => {
        focused.set(row())
        return row()
      },
      releaseFocus,
    } as unknown as TableViewportController<HilosI18nCountryRow>
    const rowWindow = createHilosI18nCountryRowWindow(controller, context)
    for (const window of [cardWindow, rowWindow]) {
      window.start()
      window.open('edit', '140')
      window.setSymbol(' IE€ ')
      await window.save(async () => true)
      window.dispose()
    }
    const payload = {
      countryId: 140,
      currencySymbol: 'IE€',
      currencyCode: 'EUR',
      defaultLocaleId: 11140,
    }
    expect(dispatch.mock.calls).toEqual([
      ['hilos_i18n_country_update', payload],
      ['hilos_i18n_country_row_update', payload],
    ])
    expect(releaseFocus).toHaveBeenCalled()
  })
})

it.each([
  ['action/hilos_i18n_country_update.json', 'card'],
  ['action/hilos_i18n_country_row_update.json', 'row'],
] as const)('exchanges %s and its replies', async (address, door) => {
  const editable = {
    ...country,
    countryId: 141,
    code: 'qx',
    catalogDefaultLocaleCode: null,
  }
  await readWireContract(address).prove(
    countryActionProofs((context) => {
      const selected = { ...row(), ...editable, rowKey: '141' }
      const controller = {
        focusedRow: createSignal(selected),
        focusRow: () => selected,
        releaseFocus: vi.fn(),
      } as unknown as TableViewportController<HilosI18nCountryRow>
      const window =
        door === 'row'
          ? createHilosI18nCountryRowWindow(controller, context)
          : createHilosI18nCountryCardWindow(
              createSignal(card(editable)),
              context,
            )
      window.start()
      window.open('edit', '141')
      window.setSymbol(' IE€ ')
      context.onClose(window.dispose)
      return submitCountryForm(window.save)
    }),
  )
})
