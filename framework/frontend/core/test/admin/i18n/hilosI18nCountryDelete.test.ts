import { describe, expect, it, vi } from 'vitest'

import {
  HILOS_I18N_COUNTRY_DELETE_ACTION,
  HILOS_I18N_COUNTRY_ROW_DELETE_ACTION,
  createHilosI18nCountryDelete,
  createHilosI18nCountryDeleteWindow,
  createHilosI18nCountryRowDelete,
  hilosI18nCountryDeleteFromCard,
  hilosI18nCountryDeleteFromRow,
  hilosI18nCountryDeleteLabel,
  hilosI18nCountryDeleteReason,
  hilosI18nCountryDeleteSourceFromCard,
  hilosI18nCountryDeleteSourceFromTable,
  hilosI18nCountryRowDeleteReason,
  type HilosI18nCountryDeleteTarget,
} from '../../../src/admin/i18n/hilosI18nCountryDelete.js'
import {
  resolveHilosI18nCountryRow,
  type HilosI18nCountryRow,
} from '../../../src/admin/i18n/hilosI18nCountries.js'
import {
  type HilosI18nCountryCard,
  type HilosI18nCountryContext,
} from '../../../src/admin/i18n/hilosI18nCountry.js'
import { createSignal } from '../../../src/state/signal.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { countryActionProofs } from './countryActionWireContract.js'
import { deleteContext, focusTable } from './deleteWindowHarness.js'

const slot = {
  countryId: 141,
  rowKey: '141',
  code: 'qx',
  name: null,
  currencySymbol: '¤',
  currencyCode: 'XQX',
  defaultLocaleId: null,
  defaultLocaleCode: null,
  enabled: true,
  isOwn: true,
  locales: [],
  catalogDefaultLocaleCode: null,
  canDelete: true,
  deleteReason: null,
  deleteDisabledReason: null,
}

describe('country deletion', () => {
  it('dispatches each page door with only countryCode and returns its handle', () => {
    const handle = {
      requestId: '1',
      loading: createSignal(false),
      done: Promise.resolve({ message: 'Country deleted.' }),
    }
    const dispatch = vi.fn(() => handle)
    const context = {
      actions: { dispatch },
    } as unknown as HilosI18nCountryContext
    expect(createHilosI18nCountryDelete(context).deleteCountry(141)).toBe(
      handle,
    )
    expect(createHilosI18nCountryRowDelete(context).deleteCountry(147)).toBe(
      handle,
    )
    expect(dispatch.mock.calls).toEqual([
      ['hilos_i18n_country_delete', { countryId: 141 }],
      ['hilos_i18n_country_row_delete', { countryId: 147 }],
    ])
  })

  it('projects the same server verdict from row and card, irrespective of enabled', () => {
    const row = resolveHilosI18nCountryRow({
      rowKey: 'qx',
      slots: { country: slot },
    })
    const target = {
      countryId: 141,
      code: 'qx',
      name: null,
      canDelete: true,
      deleteReason: null,
    }
    expect(hilosI18nCountryDeleteFromRow(row)).toEqual(target)
    expect(hilosI18nCountryRowDeleteReason(row)).toBeNull()
    expect(
      hilosI18nCountryDeleteFromCard({
        countryId: 141,
        code: 'qx',
        currencySymbol: '¤',
        currencyCode: 'XQX',
        enabled: false,
        summary: {
          ...target,
          isOwn: true,
          defaultLocaleId: null,
          defaultLocaleCode: null,
          defaultLocale: 'missing',
          localeCount: 0,
          nameCount: 0,
          locales: [],
          catalogDefaultLocaleCode: null,
        },
      }),
    ).toEqual(target)
    expect(hilosI18nCountryDeleteLabel(target)).toBe('QX')
    expect(hilosI18nCountryDeleteLabel({ ...target, name: '' })).toBe('QX')
    expect(hilosI18nCountryDeleteLabel({ ...target, name: 'Custom' })).toBe(
      'Custom',
    )
    expect(hilosI18nCountryDeleteFromCard(null)).toBeNull()
    expect(hilosI18nCountryDeleteFromRow(undefined)).toBeNull()
  })

  it.each(['known', 'locales', 'names'] as const)(
    'keeps the server reason %s',
    (reason) => {
      const row = resolveHilosI18nCountryRow({
        rowKey: 'qx',
        slots: {
          country: {
            ...slot,
            canDelete: false,
            deleteReason: reason,
            deleteDisabledReason: `A sentence the server wrote for ${reason}.`,
          },
        },
      })
      expect(hilosI18nCountryDeleteFromRow(row)?.deleteReason).toBe(reason)
      expect(hilosI18nCountryRowDeleteReason(row)).toBe(
        `A sentence the server wrote for ${reason}.`,
      )
      expect(hilosI18nCountryDeleteReason(row)).toBe(
        {
          known:
            'Cannot delete: the built-in catalog knows this country and the reflow would bring it back; switch it off instead',
          locales: 'Cannot delete: locales refer to this country',
          names: 'Cannot delete: names refer to this country',
        }[reason],
      )
    },
  )

  it.each([
    undefined,
    { ...slot, canDelete: undefined },
    { ...slot, canDelete: 'true' },
    { ...slot, deleteReason: undefined },
    { ...slot, deleteReason: 'other' },
  ])('never authorizes a missing or malformed slot', (country) => {
    expect(() =>
      resolveHilosI18nCountryRow({ rowKey: '141', slots: { country } }),
    ).toThrow()
  })
})

it.each([
  ['action/hilos_i18n_country_delete.json', createHilosI18nCountryDelete],
  [
    'action/hilos_i18n_country_row_delete.json',
    createHilosI18nCountryRowDelete,
  ],
] as const)('exchanges %s and its replies', async (address, bind) => {
  await readWireContract(address).prove(
    countryActionProofs((context) => bind(context).deleteCountry(141)),
  )
})

const quixland: HilosI18nCountryRow = { ...slot, name: 'Quixland' }
const quixlandCard: HilosI18nCountryCard = {
  countryId: 141,
  code: 'qx',
  currencySymbol: '¤',
  currencyCode: 'XQX',
  enabled: true,
  summary: {
    name: 'Quixland',
    isOwn: true,
    defaultLocaleId: null,
    defaultLocaleCode: null,
    defaultLocale: 'missing',
    localeCount: 0,
    nameCount: 0,
    locales: [],
    catalogDefaultLocaleCode: null,
    canDelete: true,
    deleteReason: null,
  },
}
const gone = { kind: 'deleted', text: 'Deleted elsewhere.' }
const changed = {
  kind: 'conflict',
  text: 'This country changed. Close this window and confirm again.',
}
const sendRow =
  (context: HilosI18nCountryContext) =>
  (target: HilosI18nCountryDeleteTarget) =>
    createHilosI18nCountryRowDelete(context).deleteCountry(target.countryId)

/** The countries list's window over a table holding Quixland. */
function listWindow() {
  const h = deleteContext()
  const table = focusTable([quixland])
  const window = createHilosI18nCountryDeleteWindow(
    h.context,
    hilosI18nCountryDeleteSourceFromTable(table.controller),
  )
  window.start()

  return { ...h, ...table, window, send: sendRow(h.context) }
}

describe('country delete window', () => {
  it('opens on a row the server offers for deletion and captures its id, code and name', () => {
    const h = listWindow()
    expect(h.window.open('missing')).toBe(false)
    expect(h.window.open('141')).toBe(true)
    expect(h.window.target.get()).toMatchObject({
      countryId: 141,
      code: 'qx',
      name: 'Quixland',
    })

    h.window.close()
    h.put('141', { ...quixland, canDelete: false, deleteReason: 'names' })
    expect(h.window.open('141')).toBe(false)
    expect(h.releaseFocus).toHaveBeenCalledTimes(2)
  })

  it('reads deleted when the country is gone or another one stands under its key', async () => {
    for (const next of [undefined, { ...quixland, countryId: 142 }]) {
      const h = listWindow()
      h.window.open('141')
      h.put('141', next)
      expect(h.window.notice.get()).toEqual(gone)
      await h.window.submit(h.send, h.run)
      expect(h.sent).toEqual([])
    }
  })

  it('reads changed on a new name, keeps it after the name returns and lets gone outrank it', () => {
    const h = listWindow()
    h.window.open('141')
    h.put('141', { ...quixland, name: null })
    expect(h.window.notice.get()).toEqual(changed)
    h.put('141', quixland)
    expect(h.window.notice.get()).toEqual(changed)
    expect(h.window.submitAvailable.get()).toBe(false)
    h.put('141', undefined)
    expect(h.window.notice.get()).toEqual(gone)
  })

  it("leaves the red button live when the server's hint closes after the window opened", () => {
    const h = listWindow()
    h.window.open('141')
    h.put('141', { ...quixland, canDelete: false, deleteReason: 'locales' })
    expect(h.window.notice.get()).toBeNull()
    expect(h.window.canSubmit.get()).toBe(true)
  })

  it('holds the country through the echo of its own deletion, closes on the success and watches again after a refusal', async () => {
    const h = listWindow()
    h.window.open('141')
    const refused = h.window.submit(h.send, h.run)
    h.put('141', undefined)
    expect(h.window.notice.get()).toBeNull()
    expect(h.window.submitAvailable.get()).toBe(true)
    h.replies[0].refuse()
    await refused
    expect(h.window.notice.get()).toEqual(gone)

    h.put('141', quixland)
    h.window.close()
    h.window.open('141')
    const own = h.window.submit(h.send, h.run)
    h.put('141', undefined)
    expect(h.window.notice.get()).toBeNull()
    h.replies[1].succeed()
    await own
    expect(h.window.openState.get()).toBe(false)
    expect(h.sent).toEqual([
      {
        action: HILOS_I18N_COUNTRY_ROW_DELETE_ACTION,
        payload: { countryId: 141 },
      },
      {
        action: HILOS_I18N_COUNTRY_ROW_DELETE_ACTION,
        payload: { countryId: 141 },
      },
    ])
  })

  it("tells the card's opener about its own success, not about a reply after the page changed", async () => {
    const h = deleteContext()
    const card = createSignal<HilosI18nCountryCard | null>(quixlandCard)
    const deleted = vi.fn()
    const window = createHilosI18nCountryDeleteWindow(
      h.context,
      hilosI18nCountryDeleteSourceFromCard(card),
      deleted,
    )
    window.start()
    const send = (target: HilosI18nCountryDeleteTarget) =>
      createHilosI18nCountryDelete(h.context).deleteCountry(target.countryId)

    expect(window.open()).toBe(true)
    card.set({
      ...quixlandCard,
      summary: { ...quixlandCard.summary, name: 'Quixia' },
    })
    expect(window.notice.get()).toEqual(changed)
    card.set(quixlandCard)
    window.close()

    window.open()
    const late = window.submit(send, h.run)
    h.nextPage()
    h.replies[0].succeed()
    await late
    expect(deleted).not.toHaveBeenCalled()

    window.open()
    const own = window.submit(send, h.run)
    card.set(null)
    h.replies[1].succeed()
    await own
    expect(deleted).toHaveBeenCalledOnce()
    expect(h.sent.map((sent) => sent.action)).toEqual([
      HILOS_I18N_COUNTRY_DELETE_ACTION,
      HILOS_I18N_COUNTRY_DELETE_ACTION,
    ])
  })
})
