import { describe, expect, it } from 'vitest'

import {
  HILOS_I18N_COUNTRY_NAME_DELETE_ACTION,
  createHilosI18nCountryNameDelete,
  createHilosI18nCountryNameDeleteWindow,
  type HilosI18nCountryNameDeleteTarget,
} from '../../../src/admin/i18n/hilosI18nCountryNameDelete.js'
import {
  type HilosI18nCountryCard,
  type HilosI18nCountryContext,
} from '../../../src/admin/i18n/hilosI18nCountry.js'
import { type HilosI18nNameRow } from '../../../src/admin/i18n/hilosI18nNames.js'
import { type ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { createSignal } from '../../../src/state/signal.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { countryActionProofs } from './countryActionWireContract.js'
import { deleteContext, focusTable } from './deleteWindowHarness.js'

const coordinates = {
  inLanguageId: 51,
  nameId: 301,
  countryId: 149,
  countryCode: 'qj',
  countryName: 'Target',
  inLanguageCode: 'qk',
  inLanguageNativeName: 'Writing',
  expectedName: '',
}

describe('country name deletion', () => {
  it.each([
    { kind: 'base', expectedName: '' },
    { kind: 'base', expectedName: '  Saved base  ' },
    { kind: 'override', expectedName: '' },
    { kind: 'override', expectedName: 'Saved correction' },
  ] as const)(
    'dispatches $kind with the literal value [$expectedName]',
    ({ kind, expectedName }) => {
      const sent: Array<{ action: string; payload: unknown }> = []
      const handle = { requestId: 'delete-name' }
      const actions = {
        dispatch: (action: string, payload: unknown) => {
          sent.push({ action, payload })
          return handle
        },
      } as unknown as ActionLifecycle
      // No store or connection is available to mutate: deletion only dispatches.
      const context = { actions } as HilosI18nCountryContext
      const target: HilosI18nCountryNameDeleteTarget =
        kind === 'base'
          ? { ...coordinates, kind, expectedName }
          : {
              ...coordinates,
              kind,
              expectedName,
              localeId: 502,
              nameId: 402,
              localeCode: 'qk-US',
            }
      const before = { ...target }
      expect(createHilosI18nCountryNameDelete(context).deleteName(target)).toBe(
        handle,
      )
      expect(sent).toEqual([
        {
          action:
            kind === 'base'
              ? 'hilos_i18n_country_name_delete'
              : 'hilos_i18n_country_name_override_delete',
          payload: {
            countryId: 149,
            inLanguageId: 51,
            nameId: kind === 'override' ? 402 : 301,
            expectedName,
            ...(kind === 'override' ? { localeId: 502 } : {}),
          },
        },
      ])
      expect(target).toEqual(before)
    },
  )
})

it.each([
  ['action/hilos_i18n_country_name_delete.json', 'base'],
  ['action/hilos_i18n_country_name_override_delete.json', 'override'],
] as const)('exchanges %s and its replies', async (address, kind) => {
  const target = { ...coordinates, countryId: 141, inLanguageId: 47 }
  await readWireContract(address).prove(
    countryActionProofs((context) =>
      createHilosI18nCountryNameDelete(context).deleteName(
        kind === 'base'
          ? { ...target, kind, nameId: 301, expectedName: 'Original' }
          : {
              ...target,
              kind,
              nameId: 302,
              localeId: 501,
              localeCode: 'qw-QX',
              expectedName: 'Correction',
            },
      ),
    ),
  )
})

const targetCard: HilosI18nCountryCard = {
  countryId: 149,
  code: 'qj',
  currencySymbol: '¤',
  currencyCode: 'XQJ',
  enabled: false,
  summary: {
    name: null,
    isOwn: true,
    defaultLocaleId: null,
    defaultLocaleCode: null,
    defaultLocale: 'missing',
    localeCount: 0,
    nameCount: 1,
    locales: [],
    catalogDefaultLocaleCode: null,
    canDelete: false,
    deleteReason: 'names',
  },
}
const writing: HilosI18nNameRow = {
  nameId: 301,
  inLanguageId: 51,
  rowKey: '51',
  code: 'qk',
  nativeName: 'Writing',
  name: 'Targetia',
  corrections: [],
}
const missing = { kind: 'deleted', text: 'The name no longer exists.' }
const changed = {
  kind: 'conflict',
  text: 'The name changed. Close this window and confirm again.',
}

/** The country names page's window over the country's name in Writing. */
function namesWindow() {
  const h = deleteContext()
  const table = focusTable([writing])
  const card = createSignal<HilosI18nCountryCard | null>({
    ...targetCard,
    summary: { ...targetCard.summary, name: 'Target' },
  })
  const window = createHilosI18nCountryNameDeleteWindow(
    h.context,
    table.controller,
    card,
  )
  window.start()
  const send = (target: HilosI18nCountryNameDeleteTarget) =>
    createHilosI18nCountryNameDelete(h.context).deleteName(target)

  return { ...h, ...table, card, window, send }
}

describe('country name delete window', () => {
  it('captures the base name with the country card, naming an unnamed country by its code', () => {
    const h = namesWindow()
    expect(h.window.open('51')).toBe(true)
    expect(h.window.target.get()).toEqual({
      ...coordinates,
      expectedName: 'Targetia',
      kind: 'base',
    })

    h.card.set(targetCard)
    expect(h.window.open('51')).toBe(true)
    expect(h.window.target.get()?.countryName).toBe('QJ')
  })

  it('reads missing for another name or another country, and changed for a new text that stays after it returns', () => {
    const h = namesWindow()
    h.window.open('51')
    h.put('51', { ...writing, name: 'Targetland' })
    expect(h.window.notice.get()).toEqual(changed)
    h.put('51', writing)
    expect(h.window.notice.get()).toEqual(changed)
    expect(h.window.submitAvailable.get()).toBe(false)

    const replaced = namesWindow()
    replaced.window.open('51')
    replaced.put('51', { ...writing, nameId: 399 })
    expect(replaced.window.notice.get()).toEqual(missing)

    const other = namesWindow()
    other.window.open('51')
    other.card.set({ ...targetCard, countryId: 150 })
    expect(other.window.notice.get()).toEqual(missing)
  })

  it('holds the name through the echo of its own deletion and closes on the success', async () => {
    const h = namesWindow()
    h.window.open('51')
    const submitting = h.window.submit(h.send, h.run)
    expect(h.sent).toEqual([
      {
        action: HILOS_I18N_COUNTRY_NAME_DELETE_ACTION,
        payload: {
          countryId: 149,
          inLanguageId: 51,
          nameId: 301,
          expectedName: 'Targetia',
        },
      },
    ])
    h.put('51', undefined)
    expect(h.window.notice.get()).toBeNull()
    expect(h.window.submitAvailable.get()).toBe(true)
    h.replies[0].succeed()
    await submitting
    expect(h.window.openState.get()).toBe(false)
  })
})
