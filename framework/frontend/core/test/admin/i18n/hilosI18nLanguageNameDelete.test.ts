import { describe, expect, it } from 'vitest'
import { readWireContract } from '../../wireContract/wireContract.js'
import { countryActionProofs as actionProofs } from './countryActionWireContract.js'

import { deleteContext, focusTable } from './deleteWindowHarness.js'

import {
  HILOS_I18N_LANGUAGE_NAME_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_NAME_OVERRIDE_DELETE_ACTION,
  createHilosI18nLanguageNameDelete,
  createHilosI18nLanguageNameDeleteWindow,
  type HilosI18nLanguageNameDeleteTarget,
} from '../../../src/admin/i18n/hilosI18nLanguageNameDelete.js'
import {
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
} from '../../../src/admin/i18n/hilosI18nLanguage.js'
import { type HilosI18nNameRow } from '../../../src/admin/i18n/hilosI18nNames.js'
import { type ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { createSignal } from '../../../src/state/signal.js'

const coordinates = {
  inLanguageId: 47,
  nameId: 301,
  languageId: 54,
  languageCode: 'qv',
  languageNativeName: 'Target',
  inLanguageCode: 'qw',
  inLanguageNativeName: 'Writing',
  expectedName: '',
}

describe('language name deletion', () => {
  it.each(['base', 'override'] as const)(
    'dispatches the exact %s payload, including a saved empty string',
    (kind) => {
      const sent: Array<{ action: string; payload: unknown }> = []
      const handle = { requestId: 'delete-name' }
      const actions = {
        dispatch: (action: string, payload: unknown) => {
          sent.push({ action, payload })
          return handle
        },
      } as unknown as ActionLifecycle
      // No store or connection is available to mutate: deletion only dispatches.
      const context = { actions } as HilosI18nLanguageContext
      const target: HilosI18nLanguageNameDeleteTarget =
        kind === 'base'
          ? { ...coordinates, kind }
          : {
              ...coordinates,
              kind,
              localeId: 502,
              nameId: 402,
              localeCode: 'qw-US',
            }
      const before = { ...target }
      expect(
        createHilosI18nLanguageNameDelete(context).deleteName(target),
      ).toBe(handle)
      expect(sent).toEqual([
        {
          action:
            kind === 'base'
              ? 'hilos_i18n_language_name_delete'
              : 'hilos_i18n_language_name_override_delete',
          payload: {
            languageId: 54,
            inLanguageId: 47,
            nameId: kind === 'override' ? 402 : 301,
            expectedName: '',
            ...(kind === 'override' ? { localeId: 502 } : {}),
          },
        },
      ])
      expect(target).toEqual(before)
    },
  )
})

it.each([
  [
    'action/hilos_i18n_language_name_delete.json',
    'base',
    'hilos_i18n_language_name_delete',
    'Name of Subject (qx) in Writing (qw) deleted.',
  ],
  [
    'action/hilos_i18n_language_name_override_delete.json',
    'override',
    'hilos_i18n_language_name_override_delete',
    'Correction qw-GB of the name of Subject (qx) removed.',
  ],
] as const)(
  'exchanges %s and its replies',
  async (address, kind, action, message) => {
    const target = {
      ...coordinates,
      languageId: 19,
      languageCode: 'qx',
      languageNativeName: 'Subject',
      inLanguageId: 20,
    }
    await readWireContract(address).prove(
      actionProofs(
        (context) =>
          createHilosI18nLanguageNameDelete(context).deleteName(
            kind === 'base'
              ? { ...target, kind, nameId: 301, expectedName: 'Original' }
              : {
                  ...target,
                  kind,
                  nameId: 302,
                  localeId: 501,
                  localeCode: 'qw-GB',
                  expectedName: 'Correction',
                },
          ),
        '',
        { action, message, reason: 'The name no longer exists.' },
      ),
    )
  },
)

const targetCard: HilosI18nLanguageCard = {
  languageId: 54,
  code: 'qv',
  nativeName: 'Target',
  rtl: false,
  enabled: false,
  summary: {
    isDefault: false,
    isOwn: true,
    localeCount: 0,
    enabledLocaleCount: 0,
    nameCount: 1,
    countrylessLocale: 'missing',
    canDelete: false,
    deleteReason: 'names',
  },
}
const writing: HilosI18nNameRow = {
  nameId: 301,
  inLanguageId: 47,
  rowKey: '47',
  code: 'qw',
  nativeName: 'Writing',
  name: 'Targetish',
  corrections: [
    {
      localeId: 502,
      countryId: 108,
      nameId: 402,
      localeCode: 'qw-US',
      countryCode: 'us',
      countryName: 'United States',
      name: '',
    },
    {
      localeId: 503,
      countryId: 109,
      nameId: null,
      localeCode: 'qw-CA',
      countryCode: 'ca',
      countryName: 'Canada',
      name: null,
    },
  ],
}
const missing = { kind: 'deleted', text: 'The name no longer exists.' }
const changed = {
  kind: 'conflict',
  text: 'The name changed. Close this window and confirm again.',
}

/**
 * The correction of qw-US replaced in a row.
 *
 * @param row The names row.
 * @param patch What changes in the correction.
 */
function withCorrection(
  row: HilosI18nNameRow,
  patch: Partial<HilosI18nNameRow['corrections'][number]>,
): HilosI18nNameRow {
  return {
    ...row,
    corrections: row.corrections.map((item) =>
      item.localeId === 502 ? { ...item, ...patch } : item,
    ),
  }
}

/** The language names page's window over Target's name in Writing. */
function namesWindow() {
  const h = deleteContext()
  const table = focusTable([writing])
  const card = createSignal<HilosI18nLanguageCard | null>(targetCard)
  const window = createHilosI18nLanguageNameDeleteWindow(
    h.context,
    table.controller,
    card,
  )
  window.start()
  const send = (target: HilosI18nLanguageNameDeleteTarget) =>
    createHilosI18nLanguageNameDelete(h.context).deleteName(target)

  return { ...h, ...table, card, window, send }
}

describe('language name delete window', () => {
  it('captures the base name or one locale correction with the text it confirms', () => {
    const h = namesWindow()
    expect(h.window.open('47')).toBe(true)
    expect(h.window.target.get()).toEqual({
      ...coordinates,
      expectedName: 'Targetish',
      kind: 'base',
    })
    expect(h.window.live.get()).toBe(writing)

    expect(h.window.open('47', 502)).toBe(true)
    expect(h.window.target.get()).toEqual({
      ...coordinates,
      nameId: 402,
      expectedName: '',
      kind: 'override',
      localeCode: 'qw-US',
      localeId: 502,
    })
  })

  it('does not open on a row without a base name, a locale without a correction or without the card', () => {
    const h = namesWindow()
    expect(h.window.open('47', 503)).toBe(false)
    expect(h.window.open('47', 999)).toBe(false)
    h.put('47', { ...writing, nameId: null, name: null, corrections: [] })
    expect(h.window.open('47')).toBe(false)
    expect(h.releaseFocus).toHaveBeenCalledTimes(3)

    h.put('47', writing)
    h.card.set(null)
    expect(h.window.open('47')).toBe(false)
    expect(h.releaseFocus).toHaveBeenCalledTimes(3)
  })

  it('reads missing when the base name is gone, another name stands in its place or the card is another language', async () => {
    const nextRows = [
      { ...writing, nameId: null, name: null, corrections: [] },
      { ...writing, name: null },
      { ...writing, nameId: 399 },
      undefined,
    ]
    for (const next of nextRows) {
      const h = namesWindow()
      h.window.open('47')
      h.put('47', next)
      expect(h.window.notice.get()).toEqual(missing)
      await h.window.submit(h.send, h.run)
      expect(h.sent).toEqual([])
    }
    const h = namesWindow()
    h.window.open('47')
    h.card.set({ ...targetCard, languageId: 55 })
    expect(h.window.notice.get()).toEqual(missing)
  })

  it('reads missing when the correction is gone or replaced, even while the base name stays', () => {
    for (const patch of [
      { nameId: null, name: null },
      { name: null },
      { nameId: 499 },
    ]) {
      const h = namesWindow()
      h.window.open('47', 502)
      h.put('47', withCorrection(writing, patch))
      expect(h.window.notice.get()).toEqual(missing)
    }
  })

  it('reads changed when the confirmed text changes under the same nameId and keeps it after the text returns', () => {
    const h = namesWindow()
    h.window.open('47')
    h.put('47', { ...writing, name: 'Target-like' })
    expect(h.window.notice.get()).toEqual(changed)
    h.put('47', writing)
    expect(h.window.notice.get()).toEqual(changed)
    expect(h.window.submitAvailable.get()).toBe(false)
    h.put('47', { ...writing, nameId: 399 })
    expect(h.window.notice.get()).toEqual(missing)

    const correction = namesWindow()
    correction.window.open('47', 502)
    correction.put('47', { ...writing, name: 'Target-like' })
    expect(correction.window.notice.get()).toBeNull()
    correction.put('47', withCorrection(writing, { name: 'Tgt' }))
    expect(correction.window.notice.get()).toEqual(changed)
  })

  it('holds the name through the echo of its own deletion and closes on the success', async () => {
    const h = namesWindow()
    h.window.open('47', 502)
    const submitting = h.window.submit(h.send, h.run)
    expect(h.sent).toEqual([
      {
        action: HILOS_I18N_LANGUAGE_NAME_OVERRIDE_DELETE_ACTION,
        payload: {
          languageId: 54,
          inLanguageId: 47,
          nameId: 402,
          expectedName: '',
          localeId: 502,
        },
      },
    ])
    h.put('47', withCorrection(writing, { nameId: null, name: null }))
    expect(h.window.notice.get()).toBeNull()
    expect(h.window.submitAvailable.get()).toBe(true)
    h.replies[0].succeed()
    await submitting
    expect(h.window.openState.get()).toBe(false)
    expect(h.releaseFocus).toHaveBeenCalledOnce()
  })

  it('watches the name again after a refusal', async () => {
    const h = namesWindow()
    h.window.open('47')
    const submitting = h.window.submit(h.send, h.run)
    expect(h.sent[0].action).toBe(HILOS_I18N_LANGUAGE_NAME_DELETE_ACTION)
    h.put('47', { ...writing, nameId: null, name: null, corrections: [] })
    h.replies[0].refuse()
    await submitting
    expect(h.window.openState.get()).toBe(true)
    expect(h.window.notice.get()).toEqual(missing)
  })
})
