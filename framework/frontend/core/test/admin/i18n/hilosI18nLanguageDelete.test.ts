import { describe, expect, it, vi } from 'vitest'
import { readWireContract } from '../../wireContract/wireContract.js'
import { countryActionProofs as actionProofs } from './countryActionWireContract.js'

import { deleteContext, focusTable } from './deleteWindowHarness.js'

import {
  HILOS_I18N_LANGUAGE_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_DELETE_COPY,
  createHilosI18nLanguageDelete,
  createHilosI18nLanguageDeleteWindow,
  hilosI18nLanguageDelete,
  hilosI18nLanguageDeleteSourceFromCard,
  hilosI18nLanguageDeleteSourceFromTable,
  hilosI18nLanguageRowDelete,
} from '../../../src/admin/i18n/hilosI18nLanguageDelete.js'
import {
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
} from '../../../src/admin/i18n/hilosI18nLanguage.js'
import { type HilosI18nLanguageRow } from '../../../src/admin/i18n/hilosI18nLanguages.js'
import { type ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { createSignal } from '../../../src/state/signal.js'

describe('language deletion', () => {
  it('reads the same server hint for a row and a card summary', () => {
    expect(
      hilosI18nLanguageDelete({ canDelete: true, deleteReason: null }),
    ).toEqual({ disabled: false, reason: null })
    for (const deleteReason of [
      'default',
      'chosen',
      'locales',
      'names',
    ] as const) {
      expect(
        hilosI18nLanguageDelete({ canDelete: false, deleteReason }),
      ).toEqual({
        disabled: true,
        reason: HILOS_I18N_LANGUAGE_DELETE_COPY.reasons[deleteReason],
      })
    }
    expect(hilosI18nLanguageDelete(null)).toEqual({
      disabled: true,
      reason: null,
    })
  })

  it("takes a row's reason as the server wrote it, not from the copy", () => {
    expect(
      hilosI18nLanguageRowDelete({
        canDelete: false,
        deleteDisabledReason: 'A sentence the server wrote.',
      }),
    ).toEqual({ disabled: true, reason: 'A sentence the server wrote.' })
    expect(
      hilosI18nLanguageRowDelete({
        canDelete: true,
        deleteDisabledReason: null,
      }),
    ).toEqual({ disabled: false, reason: null })
    expect(hilosI18nLanguageRowDelete(null)).toEqual({
      disabled: true,
      reason: null,
    })
  })

  it.each([
    HILOS_I18N_LANGUAGE_DELETE_ACTION,
    HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
  ] as const)(
    'dispatches %s with only the language code through the context',
    (action) => {
      const sent: Array<{ action: string; payload: unknown }> = []
      const handle = { requestId: 'delete-request' }
      const actions = {
        dispatch: (name: string, payload: unknown) => {
          sent.push({ action: name, payload })
          return handle
        },
      } as unknown as ActionLifecycle
      const context = { actions } as HilosI18nLanguageContext
      expect(
        createHilosI18nLanguageDelete(context, action).deleteLanguage(13),
      ).toBe(handle)
      expect(sent).toEqual([{ action, payload: { languageId: 13 } }])
    },
  )
})

it.each([
  ['action/hilos_i18n_language_delete.json', HILOS_I18N_LANGUAGE_DELETE_ACTION],
  [
    'action/hilos_i18n_language_row_delete.json',
    HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
  ],
] as const)('exchanges %s and its replies', async (address, action) => {
  await readWireContract(address).prove(
    actionProofs(
      (context) =>
        createHilosI18nLanguageDelete(context, action).deleteLanguage(19),
      '',
      {
        action,
        message: 'Language Українська (uk) deleted.',
        reason: 'Unknown language: 19',
      },
    ),
  )
})

const ukrainian: HilosI18nLanguageRow = {
  rowKey: '19',
  languageId: 19,
  code: 'uk',
  nativeName: 'Українська',
  rtl: false,
  enabled: false,
  isDefault: false,
  isOwn: true,
  canDelete: true,
  deleteReason: null,
  deleteDisabledReason: null,
}
const ukrainianCard: HilosI18nLanguageCard = {
  languageId: 19,
  code: 'uk',
  nativeName: 'Українська',
  rtl: false,
  enabled: false,
  summary: {
    isDefault: false,
    isOwn: true,
    localeCount: 0,
    enabledLocaleCount: 0,
    nameCount: 0,
    countrylessLocale: 'missing',
    canDelete: true,
    deleteReason: null,
  },
}
const gone = { kind: 'deleted', text: 'Deleted elsewhere.' }
const changed = {
  kind: 'conflict',
  text: 'This language changed. Close this window and confirm again.',
}

/** The languages list's window over a table holding Ukrainian. */
function listWindow() {
  const h = deleteContext()
  const table = focusTable([ukrainian])
  const window = createHilosI18nLanguageDeleteWindow(
    h.context,
    hilosI18nLanguageDeleteSourceFromTable(table.controller),
  )
  window.start()
  const send = (target: { languageId: number }) =>
    createHilosI18nLanguageDelete(
      h.context,
      HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
    ).deleteLanguage(target.languageId)

  return { ...h, ...table, window, send }
}

describe('language delete window', () => {
  it('opens on a row the server offers for deletion and captures its id and native name', () => {
    const h = listWindow()
    expect(h.window.open('missing')).toBe(false)
    expect(h.window.open('19')).toBe(true)
    expect(h.window.target.get()).toEqual({
      languageId: 19,
      nativeName: 'Українська',
    })
    expect(h.window.canSubmit.get()).toBe(true)

    h.window.close()
    h.put('19', { ...ukrainian, canDelete: false })
    expect(h.window.open('19')).toBe(false)
    expect(h.releaseFocus).toHaveBeenCalledTimes(2)
  })

  it('reads deleted, without a send, when the language is gone or another one stands under its key', async () => {
    for (const next of [undefined, { ...ukrainian, languageId: 20 }]) {
      const h = listWindow()
      h.window.open('19')
      h.put('19', next)
      expect(h.window.notice.get()).toEqual(gone)
      expect(h.window.submitAvailable.get()).toBe(false)
      await h.window.submit(h.send, h.run)
      expect(h.sent).toEqual([])
      expect(h.window.openState.get()).toBe(true)
    }
  })

  it('reads changed on a new native name and keeps it after the name returns, until gone outranks it', () => {
    const h = listWindow()
    h.window.open('19')
    h.put('19', { ...ukrainian, nativeName: 'Украинский' })
    expect(h.window.notice.get()).toEqual(changed)
    expect(h.window.submitAvailable.get()).toBe(false)

    h.put('19', ukrainian)
    expect(h.window.notice.get()).toEqual(changed)
    expect(h.window.submitAvailable.get()).toBe(false)

    h.put('19', undefined)
    expect(h.window.notice.get()).toEqual(gone)
    h.put('19', ukrainian)
    expect(h.window.notice.get()).toEqual(gone)
    expect(h.window.submitAvailable.get()).toBe(false)

    h.window.close()
    expect(h.window.open('19')).toBe(true)
    expect(h.window.notice.get()).toBeNull()
  })

  it("leaves the red button live when the server's hint closes after the window opened", () => {
    const h = listWindow()
    h.window.open('19')
    h.put('19', { ...ukrainian, canDelete: false, deleteReason: 'chosen' })
    expect(h.window.notice.get()).toBeNull()
    expect(h.window.canSubmit.get()).toBe(true)
  })

  it('holds the language through the echo of its own deletion and closes on the success', async () => {
    const h = listWindow()
    h.window.open('19')
    const submitting = h.window.submit(h.send, h.run)
    expect(h.sent).toEqual([
      {
        action: HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
        payload: { languageId: 19 },
      },
    ])
    h.put('19', undefined)
    expect(h.window.saving.get()).toBe(true)
    expect(h.window.notice.get()).toBeNull()
    expect(h.window.submitAvailable.get()).toBe(true)
    expect(h.window.target.get()).toEqual({
      languageId: 19,
      nativeName: 'Українська',
    })

    h.replies[0].succeed()
    await submitting
    expect(h.window.openState.get()).toBe(false)
  })

  it('watches the language again after a refusal', async () => {
    const h = listWindow()
    h.window.open('19')
    const submitting = h.window.submit(h.send, h.run)
    h.put('19', undefined)
    h.replies[0].refuse()
    await submitting
    expect(h.window.openState.get()).toBe(true)
    expect(h.window.notice.get()).toEqual(gone)
  })

  it("tells the card's opener about its own success once, and not about a reply that came after the page changed", async () => {
    const h = deleteContext()
    const card = createSignal<HilosI18nLanguageCard | null>(ukrainianCard)
    const deleted = vi.fn()
    const window = createHilosI18nLanguageDeleteWindow(
      h.context,
      hilosI18nLanguageDeleteSourceFromCard(card),
      deleted,
    )
    window.start()
    const send = (target: { languageId: number }) =>
      createHilosI18nLanguageDelete(
        h.context,
        HILOS_I18N_LANGUAGE_DELETE_ACTION,
      ).deleteLanguage(target.languageId)

    expect(window.open()).toBe(true)
    const late = window.submit(send, h.run)
    h.nextPage()
    expect(window.openState.get()).toBe(false)
    h.replies[0].succeed()
    await late
    expect(deleted).not.toHaveBeenCalled()

    expect(window.open()).toBe(true)
    const own = window.submit(send, h.run)
    card.set(null)
    expect(window.notice.get()).toBeNull()
    h.replies[1].succeed()
    await own
    expect(window.openState.get()).toBe(false)
    expect(deleted).toHaveBeenCalledOnce()
    expect(h.sent.map((sent) => sent.action)).toEqual([
      HILOS_I18N_LANGUAGE_DELETE_ACTION,
      HILOS_I18N_LANGUAGE_DELETE_ACTION,
    ])
  })

  it('opens from the card only while it offers deletion and reads a renamed card as changed', () => {
    const h = deleteContext()
    const card = createSignal<HilosI18nLanguageCard | null>({
      ...ukrainianCard,
      summary: { ...ukrainianCard.summary, canDelete: false },
    })
    const window = createHilosI18nLanguageDeleteWindow(
      h.context,
      hilosI18nLanguageDeleteSourceFromCard(card),
    )
    window.start()
    expect(window.open()).toBe(false)

    card.set(ukrainianCard)
    expect(window.open()).toBe(true)
    card.set({ ...ukrainianCard, nativeName: 'Украинский' })
    expect(window.notice.get()).toEqual(changed)
  })
})
