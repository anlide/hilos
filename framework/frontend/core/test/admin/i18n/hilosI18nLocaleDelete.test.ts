import { describe, expect, it, vi } from 'vitest'
import { readWireContract } from '../../wireContract/wireContract.js'
import { countryActionProofs as actionProofs } from './countryActionWireContract.js'

import { deleteContext, focusTable } from './deleteWindowHarness.js'

import {
  createHilosI18nLocaleDelete,
  createHilosI18nLocaleDeleteWindow,
  HILOS_I18N_LOCALE_DELETE_ACTION,
  HILOS_I18N_LOCALE_DELETE_COPY,
  type HilosI18nLocaleDeleteTarget,
} from '../../../src/admin/i18n/hilosI18nLocaleDelete.js'
import {
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
} from '../../../src/admin/i18n/hilosI18nLanguage.js'
import { type HilosI18nLocaleRow } from '../../../src/admin/i18n/hilosI18nLocales.js'
import { createSignal } from '../../../src/state/signal.js'

describe('locale deletion', () => {
  it.each([
    [108, 12108],
    [null, 12000],
  ] as const)(
    'dispatches the captured locale and parent IDs, including countryId=%s',
    (countryId, localeId) => {
      const handle = {
        requestId: 'delete-locale',
        loading: createSignal(false),
        done: Promise.resolve({ message: 'Locale deleted.' }),
      }
      const dispatch = vi.fn(() => handle)
      const context = {
        actions: { dispatch },
      } as unknown as HilosI18nLanguageContext
      expect(
        createHilosI18nLocaleDelete(context).deleteLocale(
          12,
          countryId,
          localeId,
        ),
      ).toBe(handle)
      expect(HILOS_I18N_LOCALE_DELETE_ACTION).toBe('hilos_i18n_locale_delete')
      expect(dispatch.mock.calls).toEqual([
        ['hilos_i18n_locale_delete', { languageId: 12, countryId, localeId }],
      ])
    },
  )

  it('distinguishes a pair from the countryless locale and explains all three refusals', () => {
    const copy = HILOS_I18N_LOCALE_DELETE_COPY
    expect(copy.title('Русский', 'Украина')).toBe(
      'Delete locale · Русский in Украина',
    )
    expect(copy.title('Русский', null)).toBe(
      'Delete locale · Русский without a country',
    )
    expect(copy.body('ru', 'ua')).toContain('removes the formats of this pair')
    expect(copy.body('ru', 'ua')).toContain('countryless locale — ru')
    expect(copy.body('ru', null)).toContain('removes the base formats of ru')
    expect(copy.body('ru', null)).toContain('fall back to the default language')
    expect(copy.note).toContain('Switch the locale off')
    expect(copy.note).toContain('choose another locale for that country first')
    expect(copy.note).toContain('language or country name overrides')
    expect(copy.note).toContain('deletion never removes them')
  })
})

it('exchanges language and country locale deletions and their replies', async () => {
  const proofs = (countryId: number | null, localeId: number, code: string) =>
    actionProofs(
      (context) =>
        createHilosI18nLocaleDelete(context).deleteLocale(
          19,
          countryId,
          localeId,
        ),
      countryId === null ? 'language-' : 'country-',
      {
        action: 'hilos_i18n_locale_delete',
        message: `Locale ${code} deleted.`,
        reason: `Unknown locale: ${localeId}`,
      },
    )
  await readWireContract('action/hilos_i18n_locale_delete.json').prove({
    ...proofs(null, 501, 'qx'),
    ...proofs(101, 502, 'qx-GB'),
  })
})

const englishCard: HilosI18nLanguageCard = {
  languageId: 11,
  code: 'en',
  nativeName: 'English',
  rtl: false,
  enabled: true,
  summary: {
    isDefault: false,
    isOwn: false,
    localeCount: 1,
    enabledLocaleCount: 0,
    nameCount: 0,
    countrylessLocale: 'missing',
    canDelete: false,
    deleteReason: 'locales',
  },
}
const british: HilosI18nLocaleRow = {
  languageId: 11,
  countryId: 101,
  localeId: 11101,
  rowKey: '11:101',
  countryCode: 'gb',
  countryName: 'United Kingdom',
  localeCode: 'en-GB',
  enabled: false,
  isCountryDefault: false,
  formats: {
    date: 'DD/MM/YYYY',
    time: 'HH:mm:ss',
    number: '1,000.00',
    phone: '+XX-XXXX-XXXX',
    address: 'Street, House, City, Index',
    measurement: 'metric',
    collation: 'und',
    firstWeekday: 1,
  },
  catalogFormats: null,
}
const gone = { kind: 'deleted', text: 'Deleted elsewhere.' }
const changed = {
  kind: 'conflict',
  text: 'This locale changed. Close this window and confirm again.',
}

/** The locales page's window over English and its British pair. */
function localesWindow() {
  const h = deleteContext()
  const table = focusTable([british])
  const card = createSignal<HilosI18nLanguageCard | null>(englishCard)
  const window = createHilosI18nLocaleDeleteWindow(
    h.context,
    table.controller,
    card,
  )
  window.start()
  const send = (target: HilosI18nLocaleDeleteTarget) =>
    createHilosI18nLocaleDelete(h.context).deleteLocale(
      target.languageId,
      target.countryId,
      target.localeId,
    )

  return { ...h, ...table, card, window, send }
}

describe('locale delete window', () => {
  it('opens on a pair with a locale under its language card and captures what the body names', () => {
    const h = localesWindow()
    expect(h.window.open('11:101')).toBe(true)
    expect(h.window.target.get()).toEqual({
      languageId: 11,
      countryId: 101,
      localeId: 11101,
      languageCode: 'en',
      countryCode: 'gb',
      localeCode: 'en-GB',
      nativeName: 'English',
      countryLabel: 'United Kingdom',
    })
  })

  it('does not open on a pair without a locale, nor without its language card', () => {
    const h = localesWindow()
    h.put('11:101', {
      ...british,
      localeId: null,
      localeCode: null,
      enabled: null,
      formats: null,
    })
    expect(h.window.open('11:101')).toBe(false)
    h.put('11:101', { ...british, formats: null })
    expect(h.window.open('11:101')).toBe(false)
    expect(h.releaseFocus).toHaveBeenCalledTimes(2)

    h.put('11:101', british)
    h.card.set(null)
    expect(h.window.open('11:101')).toBe(false)
    expect(h.window.open('missing')).toBe(false)
    expect(h.releaseFocus).toHaveBeenCalledTimes(2)
  })

  it('reads deleted when the locale is gone, another one stands at its pair or the card is another language', async () => {
    const nextRows = [
      { ...british, localeId: null, localeCode: null, formats: null },
      { ...british, localeId: 11999 },
    ]
    for (const next of nextRows) {
      const h = localesWindow()
      h.window.open('11:101')
      h.put('11:101', next)
      expect(h.window.notice.get()).toEqual(gone)
      await h.window.submit(h.send, h.run)
      expect(h.sent).toEqual([])
    }
    const h = localesWindow()
    h.window.open('11:101')
    h.card.set({ ...englishCard, languageId: 12 })
    expect(h.window.notice.get()).toEqual(gone)
  })

  it('reads changed when a label the body names changes, and keeps it after the label returns', () => {
    const h = localesWindow()
    h.window.open('11:101')
    h.put('11:101', { ...british, countryName: 'Great Britain' })
    expect(h.window.notice.get()).toEqual(changed)
    h.put('11:101', british)
    expect(h.window.notice.get()).toEqual(changed)
    expect(h.window.submitAvailable.get()).toBe(false)

    const card = localesWindow()
    card.window.open('11:101')
    card.card.set({ ...englishCard, nativeName: 'Anglais' })
    expect(card.window.notice.get()).toEqual(changed)
    card.put('11:101', undefined)
    expect(card.window.notice.get()).toEqual(gone)
  })

  it('holds the locale through the echo of its own deletion and closes on the success', async () => {
    const h = localesWindow()
    h.window.open('11:101')
    const submitting = h.window.submit(h.send, h.run)
    expect(h.sent).toEqual([
      {
        action: HILOS_I18N_LOCALE_DELETE_ACTION,
        payload: { languageId: 11, countryId: 101, localeId: 11101 },
      },
    ])
    h.put('11:101', { ...british, localeId: null, localeCode: null })
    expect(h.window.notice.get()).toBeNull()
    expect(h.window.submitAvailable.get()).toBe(true)
    h.replies[0].succeed()
    await submitting
    expect(h.window.openState.get()).toBe(false)
  })

  it('closes when the page changes', () => {
    const h = localesWindow()
    h.window.open('11:101')
    h.nextPage()
    expect(h.window.openState.get()).toBe(false)
    expect(h.releaseFocus).toHaveBeenCalledOnce()
  })
})
