// The Angular delete confirmation of a country name: the base, whose cascade
// and whose return from the built-in catalog it says, and one correction, whose
// base it shows as the inheritance; the value it removes fixed at opening, an
// empty one said as a saved value; its own echo held until the ack, an external
// disappearance said and blocking the confirm, a refusal that stays, a busy
// action that holds every close and that the page can read, and a viewer of the
// admin view mode who opens and reads it but cannot confirm. The dispatch is
// the core's and is tested there.
import { signal } from '@angular/core'
import {
  HilosPages,
  createSignal,
  subscribeSignal,
  type TableViewportController,
} from '@hilos/core/base'
import {
  HILOS_I18N_COUNTRY_NAME_DELETE_COPY,
  createHilosI18nCountryNameDeleteWindow,
} from '@hilos/core/admin/i18n'
import type {
  HilosI18nCountryCard,
  HilosI18nCountryNameDeleteTarget,
  HilosI18nNameRow,
} from '@hilos/core/admin/i18n'
import { describe, expect, it, onTestFinished } from 'vitest'

import { HilosI18nCountryNameDelete } from '../src/admin/i18n/details/HilosI18nCountryNameDelete.js'
import { HILOS_ADMIN_VIEW_MODE } from '../src/hilosLookOnly.js'
import { i18nBench, mountOver, usInEnglish } from './helpers/hilosI18n.js'

const coordinates = {
  inLanguageId: 11,
  nameId: 301,
  countryId: 102,
  countryCode: 'us',
  countryName: 'United States',
  inLanguageCode: 'en',
  inLanguageNativeName: 'English',
}
const base: HilosI18nCountryNameDeleteTarget = {
  ...coordinates,
  kind: 'base',
  expectedName: 'United States',
}
const emptyCorrection: HilosI18nCountryNameDeleteTarget = {
  ...coordinates,
  kind: 'override',
  localeId: 502,
  nameId: 402,
  localeCode: 'en-US',
  expectedName: '',
}

function setup(
  target: HilosI18nCountryNameDeleteTarget = base,
  viewer = false,
) {
  const bench = i18nBench(HilosPages.I18N_COUNTRY_NAMES, [])
  // The names page's window over a scripted table focus and card.
  const focusedRow = createSignal<HilosI18nNameRow | undefined>(undefined)
  const controller = {
    focusedRow,
    focusRow(): HilosI18nNameRow {
      focusedRow.set(usInEnglish)
      return usInEnglish
    },
    releaseFocus: () => focusedRow.set(undefined),
  } as unknown as TableViewportController<HilosI18nNameRow>
  const remove = createHilosI18nCountryNameDeleteWindow(
    bench.context,
    controller,
    createSignal<HilosI18nCountryCard | null>({
      countryId: 102,
      code: 'us',
      summary: { name: 'United States' },
    } as HilosI18nCountryCard),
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
    HilosI18nCountryNameDelete,
    bench,
    { remove, context: bench.context },
    [{ provide: HILOS_ADMIN_VIEW_MODE, useValue: signal(viewer).asReadonly() }],
  )
  const localeId = target.kind === 'override' ? target.localeId : undefined
  // Open once the window is in the document, as a click on the row does.
  view.act(() => remove.open(usInEnglish.rowKey, localeId))
  const source = (next: HilosI18nNameRow | null): void =>
    view.act(() => focusedRow.set(next ?? undefined))
  const reopen = (): void =>
    view.act(() => remove.open(usInEnglish.rowKey, localeId))
  const confirm = () =>
    view.el<HTMLButtonElement>('i18n-country-name-delete-confirm')!

  return {
    ...bench,
    ...view,
    remove,
    source,
    reopen,
    confirm,
    closed: () => closed,
  }
}

describe('HilosI18nCountryNameDelete', () => {
  it('says the base cascade and the catalog return, and deletes through its own echo, closing only on the ack', async () => {
    const h = setup()
    expect(document.activeElement?.getAttribute('role')).toBe('dialog')
    expect(
      document.querySelector('[role="dialog"]')?.getAttribute('aria-label'),
    ).toBe('Delete name · United States in English')
    const window = h.el('i18n-country-name-delete-window')!
    expect(window.textContent).toContain('United States (US) ·')
    expect(window.textContent).toContain('English (en)')
    expect(window.textContent).toContain(
      HILOS_I18N_COUNTRY_NAME_DELETE_COPY.cascade,
    )
    expect(window.textContent).toContain(
      HILOS_I18N_COUNTRY_NAME_DELETE_COPY.catalog,
    )
    expect(window.textContent).not.toContain(
      HILOS_I18N_COUNTRY_NAME_DELETE_COPY.inherited,
    )
    expect(h.confirm().textContent?.trim()).toBe('Delete')
    h.click('i18n-country-name-delete-confirm')
    h.click('i18n-country-name-delete-confirm')
    expect(h.calls).toHaveLength(1)
    expect(h.calls[0]).toMatchObject({
      action: 'hilos_i18n_country_name_delete',
      payload: {
        countryId: 102,
        inLanguageId: 11,
        nameId: 301,
        expectedName: 'United States',
      },
    })
    expect(h.remove.saving.get()).toBe(true)
    expect(
      h.el<HTMLButtonElement>('i18n-country-name-delete-cancel')?.disabled,
    ).toBe(true)
    expect(h.el<HTMLButtonElement>('modal-close')?.disabled).toBe(true)
    h.escape()
    h.source({ ...usInEnglish, name: null, corrections: [] })
    expect(h.el('modal')).not.toBeNull()
    expect(h.confirm().disabled).toBe(false)
    expect(h.el('i18n-country-name-delete-window')?.textContent).not.toContain(
      'The name no longer exists.',
    )
    expect(h.closed()).toBe(0)
    await h.settle(() => h.succeed())
    expect(h.closed()).toBe(1)
    expect(h.remove.saving.get()).toBe(false)
  })

  it('says a saved empty correction and the base it inherits, and removes only that locale', async () => {
    const h = setup(emptyCorrection)
    const window = h.el('i18n-country-name-delete-window')!
    expect(window.textContent).toContain('English (en) · en-US')
    expect(window.textContent).toContain('Empty value')
    expect(window.querySelector('.visually-hidden')?.textContent).toContain(
      'A saved empty string, not an absent name.',
    )
    expect(window.textContent).toContain('Base name to inherit:')
    expect(window.textContent).toContain('United States')
    expect(window.textContent).toContain(
      HILOS_I18N_COUNTRY_NAME_DELETE_COPY.overrideNote,
    )
    expect(h.confirm().textContent?.trim()).toBe('Remove')
    h.click('i18n-country-name-delete-confirm')
    expect(h.calls[0]).toMatchObject({
      action: 'hilos_i18n_country_name_override_delete',
      payload: {
        countryId: 102,
        inLanguageId: 11,
        nameId: 402,
        localeId: 502,
        expectedName: '',
      },
    })
    await h.settle(() => h.refuse(0, 'The name changed in the meantime.'))
    expect(h.el('modal')).not.toBeNull()
    expect(h.el('i18n-country-name-delete-error')?.textContent).toContain(
      'The name changed in the meantime.',
    )
    expect(h.closed()).toBe(0)
  })

  it('says an inherited base that is a saved empty value', () => {
    const h = setup(emptyCorrection)
    h.source({ ...usInEnglish, name: '' })
    const values = [
      ...(h
        .el('i18n-country-name-delete-window')
        ?.querySelectorAll('.visually-hidden') ?? []),
    ]
    expect(values).toHaveLength(2)
  })

  it('keeps the value fixed at opening and blocks the confirm with a conflict when the live row changes it', () => {
    const h = setup()
    h.source({ ...usInEnglish, name: 'Newer' })
    expect(h.el('i18n-country-name-delete-window')?.textContent).toContain(
      'United States',
    )
    expect(h.el('i18n-country-name-delete-notice')?.textContent).toContain(
      HILOS_I18N_COUNTRY_NAME_DELETE_COPY.changed,
    )
    expect(h.confirm().disabled).toBe(true)
    expect(h.confirm().textContent?.trim()).toBe('Delete')
    h.confirm().click()
    expect(h.calls).toHaveLength(0)
    h.source(usInEnglish)
    expect(h.el('i18n-country-name-delete-notice')?.textContent).toContain(
      HILOS_I18N_COUNTRY_NAME_DELETE_COPY.changed,
    )
    expect(h.confirm().disabled).toBe(true)
    h.source(null)
    expect(h.el('i18n-country-name-delete-notice')?.textContent).toContain(
      'The name no longer exists.',
    )
    expect(
      h.el<HTMLButtonElement>('i18n-country-name-delete-cancel')?.disabled,
    ).toBe(false)
  })

  it.each([
    ['base', base, null],
    [
      'row',
      base,
      { ...usInEnglish, inLanguageId: 15, rowKey: '15', code: 'es' },
    ],
    [
      'correction',
      emptyCorrection,
      {
        ...usInEnglish,
        corrections: usInEnglish.corrections.map((item) => ({
          ...item,
          nameId: null,
          name: null,
        })),
      },
    ],
  ] as const)(
    'stays open over a %s gone elsewhere, saying so and blocking the confirm',
    (_, target, source: HilosI18nNameRow | null) => {
      const h = setup(target)
      h.source(source)
      expect(h.el('modal')).not.toBeNull()
      expect(h.el('i18n-country-name-delete-notice')?.textContent).toContain(
        'The name no longer exists.',
      )
      expect(h.confirm().disabled).toBe(true)
      h.confirm().click()
      expect(h.calls).toHaveLength(0)
      h.source(usInEnglish)
      expect(h.el('i18n-country-name-delete-notice')?.textContent).toContain(
        'The name no longer exists.',
      )
      expect(h.confirm().disabled).toBe(true)
      h.click('i18n-country-name-delete-cancel')
      expect(h.closed()).toBe(1)
    },
  )

  it('lets a viewer read the window and cancel while the confirm sends nothing', () => {
    const h = setup(base, true)
    expect(h.el('i18n-country-name-delete-window')).not.toBeNull()
    expect(h.confirm().disabled).toBe(true)
    expect(h.confirm().getAttribute('aria-describedby')).toBeTruthy()
    h.confirm().click()
    expect(h.calls).toHaveLength(0)
    h.click('i18n-country-name-delete-cancel')
    expect(h.closed()).toBe(1)
  })

  it('leaves a new opening alone when the ack of an earlier one lands', async () => {
    const h = setup()
    h.click('i18n-country-name-delete-confirm')
    // A new page closes the window, even while its deletion is in flight.
    h.act(() => h.context.scopes.openPage(HilosPages.I18N_COUNTRY_NAMES))
    expect(h.closed()).toBe(1)
    h.reopen()
    await h.settle(() => h.succeed())
    expect(h.closed()).toBe(1)
    expect(h.el('modal')).not.toBeNull()
    expect(h.confirm().disabled).toBe(false)
  })
})
