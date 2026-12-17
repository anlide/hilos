// The Angular delete confirmation of a locale over its core window: the pair's
// codes and labels the window fixed, an in-place label change that disables
// the confirm until the window opens again, the countryless pair sent with a null country, its own echo held
// until the ack, an external disappearance said and blocking the confirm, the
// server's three refusals — an enabled locale, a country's default, any name
// override, empty ones included — each kept in the reserved row with a retry, a
// busy action that holds every close, and a viewer of the admin view mode. The
// dispatch is the core's and is tested there.
import { signal } from '@angular/core'
import {
  HilosPages,
  createSignal,
  subscribeSignal,
  type TableViewportController,
} from '@hilos/core/base'
import {
  HILOS_I18N_LOCALE_DELETE_COPY,
  createHilosI18nLocaleDelete,
  createHilosI18nLocaleDeleteWindow,
} from '@hilos/core/admin/i18n'
import type {
  HilosI18nLanguageCard,
  HilosI18nLocaleDeleteTarget,
  HilosI18nLocaleFormats,
  HilosI18nLocaleRow,
} from '@hilos/core/admin/i18n'
import { describe, expect, it, onTestFinished } from 'vitest'

import { HilosI18nLocaleDelete } from '../src/admin/i18n/details/HilosI18nLocaleDelete.js'
import { HILOS_ADMIN_VIEW_MODE } from '../src/hilosLookOnly.js'
import { i18nBench, mountOver } from './helpers/hilosI18n.js'

const ukraine: HilosI18nLocaleDeleteTarget = {
  languageId: 19,
  countryId: 108,
  localeId: 19108,
  languageCode: 'uk',
  countryCode: 'ua',
  localeCode: 'uk-UA',
  nativeName: 'Українська',
  countryLabel: 'Україна',
}
const countryless: HilosI18nLocaleDeleteTarget = {
  ...ukraine,
  countryId: null,
  countryCode: null,
  localeId: 19000,
  localeCode: 'uk',
  countryLabel: null,
}

/**
 * The language card and the locales-table row a target stands for.
 *
 * @param target What the body names.
 */
function liveOf(target: HilosI18nLocaleDeleteTarget): {
  card: HilosI18nLanguageCard
  row: HilosI18nLocaleRow
} {
  return {
    card: {
      languageId: target.languageId,
      code: target.languageCode,
      nativeName: target.nativeName,
    } as HilosI18nLanguageCard,
    row: {
      localeId: target.localeId,
      countryId: target.countryId,
      languageId: target.languageId,
      rowKey: `${target.languageId}:${target.countryId}`,
      countryCode: target.countryCode,
      countryName: target.countryLabel,
      localeCode: target.localeCode,
      enabled: false,
      isCountryDefault: false,
      formats: {} as HilosI18nLocaleFormats,
      catalogFormats: null,
    },
  }
}

function setup(target = ukraine, viewer = false) {
  const bench = i18nBench(HilosPages.I18N_LANGUAGE_LOCALES, [])
  // The locales page's window over a scripted table focus and card.
  const card = createSignal<HilosI18nLanguageCard | null>(liveOf(target).card)
  const focusedRow = createSignal<HilosI18nLocaleRow | undefined>(undefined)
  const controller = {
    focusedRow,
    focusRow(): HilosI18nLocaleRow {
      focusedRow.set(liveOf(target).row)
      return liveOf(target).row
    },
    releaseFocus: () => focusedRow.set(undefined),
  } as unknown as TableViewportController<HilosI18nLocaleRow>
  const remove = createHilosI18nLocaleDeleteWindow(
    bench.context,
    controller,
    card,
  )
  remove.start()
  onTestFinished(() => remove.dispose())
  let closed = 0
  onTestFinished(
    subscribeSignal(remove.openState, () => {
      if (!remove.openState.get()) closed++
    }),
  )
  const view = mountOver(
    HilosI18nLocaleDelete,
    bench,
    {
      remove,
      deleteLocale: createHilosI18nLocaleDelete(bench.context).deleteLocale,
    },
    [{ provide: HILOS_ADMIN_VIEW_MODE, useValue: signal(viewer).asReadonly() }],
  )
  // Open once the window is in the document, as a click on the row does.
  view.act(() => remove.open(liveOf(target).row.rowKey))
  const source = (next: HilosI18nLocaleDeleteTarget | null): void =>
    view.act(() => {
      if (next === null) {
        focusedRow.set(undefined)
        return
      }
      card.set(liveOf(next).card)
      focusedRow.set(liveOf(next).row)
    })
  const reopen = (): void =>
    view.act(() => {
      remove.close()
      remove.open(liveOf(target).row.rowKey)
    })
  const confirm = () =>
    view.el<HTMLButtonElement>('i18n-locale-delete-confirm')!

  return { ...bench, ...view, source, reopen, confirm, closed: () => closed }
}

describe('HilosI18nLocaleDelete', () => {
  it('deletes the pair through its own echo and closes only on the ack', async () => {
    const h = setup()
    expect(document.activeElement?.getAttribute('role')).toBe('dialog')
    expect(
      document.querySelector('[role="dialog"]')?.getAttribute('aria-label'),
    ).toBe('Delete locale · Українська in Україна')
    expect(h.el('i18n-locale-delete-window')?.textContent).toContain(
      'Remove any language or country name overrides for this locale first',
    )
    h.click('i18n-locale-delete-confirm')
    h.click('i18n-locale-delete-confirm')
    expect(h.calls).toHaveLength(1)
    expect(h.calls[0]).toMatchObject({
      action: 'hilos_i18n_locale_delete',
      payload: { languageId: 19, countryId: 108, localeId: 19108 },
    })
    expect(h.el<HTMLButtonElement>('i18n-locale-delete-cancel')?.disabled).toBe(
      true,
    )
    expect(h.el<HTMLButtonElement>('modal-close')?.disabled).toBe(true)
    h.escape()
    h.source(null)
    expect(h.el('modal')).not.toBeNull()
    expect(h.confirm().disabled).toBe(false)
    expect(h.el('i18n-locale-delete-window')?.textContent).not.toContain(
      'Deleted elsewhere.',
    )
    await h.settle(() => h.succeed())
    expect(h.closed()).toBe(1)
  })

  it('sends the countryless pair with a null country, never an empty one', () => {
    const h = setup(countryless)
    expect(h.el('i18n-locale-delete-window')?.textContent).toContain(
      'This removes the base formats of uk.',
    )
    h.click('i18n-locale-delete-confirm')
    expect(h.calls[0]?.payload).toEqual({
      languageId: 19,
      countryId: null,
      localeId: 19000,
    })
  })

  it.each([
    'Switch the locale off before deleting it.',
    'This locale is the default of a country.',
    'Language or country name overrides still use this locale.',
  ])(
    'keeps the server refusal "%s" in the window and lets it retry',
    async (reason) => {
      const h = setup()
      h.click('i18n-locale-delete-confirm')
      await h.settle(() => h.refuse(0, reason))
      expect(h.el('modal')).not.toBeNull()
      expect(h.el('i18n-locale-delete-error')?.textContent).toContain(reason)
      expect(h.confirm().disabled).toBe(false)
      h.click('i18n-locale-delete-confirm')
      expect(h.calls).toHaveLength(2)
      expect(h.closed()).toBe(0)
    },
  )

  it.each([
    ['gone', null],
    [
      'another pair',
      { ...ukraine, localeId: 19146, localeCode: 'uk-PL', countryCode: 'pl' },
    ],
  ] as const)(
    'stays open over a locale %s elsewhere, saying so and blocking the confirm',
    (_, source) => {
      const h = setup()
      h.source(source)
      expect(h.el('i18n-locale-delete-notice')?.textContent).toContain(
        'Deleted elsewhere.',
      )
      expect(h.confirm().disabled).toBe(true)
      h.confirm().click()
      expect(h.calls).toHaveLength(0)
      h.source(ukraine)
      expect(h.el('i18n-locale-delete-notice')?.textContent).toContain(
        'Deleted elsewhere.',
      )
      expect(h.confirm().disabled).toBe(true)
      h.click('i18n-locale-delete-cancel')
      expect(h.closed()).toBe(1)
    },
  )

  it.each([{ nativeName: 'Нова назва' }, { countryLabel: 'Нова країна' }])(
    'blocks the confirm with a conflict when a label it names changes in place, and a returned label does not revive it (%o)',
    (changed) => {
      const h = setup()
      h.source({ ...ukraine, ...changed })
      expect(
        document.querySelector('[role="dialog"]')?.getAttribute('aria-label'),
      ).toBe('Delete locale · Українська in Україна')
      expect(h.el('i18n-locale-delete-notice')?.textContent).toContain(
        HILOS_I18N_LOCALE_DELETE_COPY.changed,
      )
      expect(h.confirm().disabled).toBe(true)
      expect(h.confirm().textContent).toContain(
        HILOS_I18N_LOCALE_DELETE_COPY.confirm,
      )
      h.confirm().click()
      expect(h.calls).toHaveLength(0)
      h.source(ukraine)
      expect(h.el('i18n-locale-delete-notice')?.textContent).toContain(
        HILOS_I18N_LOCALE_DELETE_COPY.changed,
      )
      expect(h.confirm().disabled).toBe(true)
      h.source(null)
      expect(h.el('i18n-locale-delete-notice')?.textContent).toContain(
        'Deleted elsewhere.',
      )
      expect(
        h.el<HTMLButtonElement>('i18n-locale-delete-cancel')?.disabled,
      ).toBe(false)
    },
  )

  it('lets a viewer read the window and cancel while the confirm sends nothing', () => {
    const h = setup(ukraine, true)
    expect(h.confirm().disabled).toBe(true)
    expect(h.confirm().getAttribute('aria-describedby')).toBeTruthy()
    h.confirm().click()
    expect(h.calls).toHaveLength(0)
    h.click('i18n-locale-delete-cancel')
    expect(h.closed()).toBe(1)
  })

  it('opens again without the refusal of the previous visit', async () => {
    const h = setup()
    h.click('i18n-locale-delete-confirm')
    await h.settle(() =>
      h.refuse(0, 'Switch the locale off before deleting it.'),
    )
    h.reopen()
    expect(h.el('i18n-locale-delete-error')?.textContent).not.toContain(
      'Switch the locale off',
    )
  })
})
