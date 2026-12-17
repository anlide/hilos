import { useState } from 'react'
import { act, fireEvent } from '@testing-library/react'
import { describe, expect, it, onTestFinished } from 'vitest'
import {
  HILOS_I18N_LOCALE_DELETE_COPY,
  createHilosI18nLocaleDelete,
  createHilosI18nLocaleDeleteWindow,
  type HilosI18nLanguageCard,
  type HilosI18nLocaleDeleteTarget,
  type HilosI18nLocaleFormats,
  type HilosI18nLocaleRow,
} from '@hilos/core/admin/i18n'
import {
  createSignal,
  hilosToasts,
  type TableViewportController,
} from '@hilos/core/base'
import { HilosI18nLocaleDelete } from '../src/admin/i18n/details/HilosI18nLocaleDelete.js'
import { HilosAdminViewModeContext } from '../src/hilosLookOnly.js'
import { harness, el, click, settle } from './hilosI18nHarness.js'

const target: HilosI18nLocaleDeleteTarget = {
  languageId: 19,
  countryId: 101,
  localeId: 19101,
  languageCode: 'uk',
  countryCode: 'gb',
  localeCode: 'uk-GB',
  nativeName: 'Українська',
  countryLabel: 'United Kingdom',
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

function setup(viewer = false, countryless = false) {
  const h = harness(),
    selected = countryless
      ? {
          ...target,
          countryId: null,
          countryCode: null,
          localeId: 19000,
          localeCode: 'uk',
          countryLabel: null,
        }
      : target
  // The locales page's window over a scripted table focus and card.
  const card = createSignal<HilosI18nLanguageCard | null>(liveOf(selected).card)
  const focusedRow = createSignal<HilosI18nLocaleRow | undefined>(undefined)
  const controller = {
    focusedRow,
    focusRow(): HilosI18nLocaleRow {
      focusedRow.set(liveOf(selected).row)
      return liveOf(selected).row
    },
    releaseFocus: () => focusedRow.set(undefined),
  } as unknown as TableViewportController<HilosI18nLocaleRow>
  const remove = createHilosI18nLocaleDeleteWindow(h.context, controller, card)
  remove.start()
  onTestFinished(() => remove.dispose())
  remove.open(liveOf(selected).row.rowKey)
  let setViewer: (viewer: boolean) => void = () => {}
  function Test() {
    const [mode, updateViewer] = useState(viewer)
    setViewer = updateViewer
    return (
      <HilosAdminViewModeContext.Provider value={mode}>
        <HilosI18nLocaleDelete
          remove={remove}
          deleteLocale={createHilosI18nLocaleDelete(h.context).deleteLocale}
        />
      </HilosAdminViewModeContext.Provider>
    )
  }
  const view = h.mount(<Test />)
  return {
    ...h,
    view,
    remove,
    source: (row: HilosI18nLocaleDeleteTarget | null) =>
      act(() => {
        if (row === null) {
          focusedRow.set(undefined)
          return
        }
        card.set(liveOf(row).card)
        focusedRow.set(liveOf(row).row)
      }),
    viewer: (value: boolean) => act(() => setViewer(value)),
    selected,
  }
}

describe('React locale deletion', () => {
  it.each([false, true])(
    'keeps frozen labels and target through its own echo (countryless %s)',
    async (countryless) => {
      const h = setup(false, countryless)
      expect(document.activeElement?.getAttribute('role')).toBe('dialog')
      expect(
        el('i18n-locale-delete-window')
          .closest('[role="dialog"]')
          ?.getAttribute('aria-label'),
      ).toContain('Українська')
      click('i18n-locale-delete-confirm')
      click('i18n-locale-delete-confirm')
      expect(h.calls).toHaveLength(1)
      expect(h.calls[0]).toMatchObject({
        action: 'hilos_i18n_locale_delete',
        payload: {
          languageId: 19,
          countryId: countryless ? null : 101,
          localeId: countryless ? 19000 : 19101,
        },
      })
      h.source(null)
      click('modal-close')
      click('modal')
      fireEvent.keyDown(el('modal'), { key: 'Escape' })
      expect(el<HTMLButtonElement>('i18n-locale-delete-cancel').disabled).toBe(
        true,
      )
      expect(el('i18n-locale-delete-notice')).toBeNull()
      expect(el<HTMLButtonElement>('i18n-locale-delete-confirm').disabled).toBe(
        false,
      )
      await settle(() => h.succeed(0, 'Server deleted locale'))
      expect(el('i18n-locale-delete-window')).toBeNull()
      expect(
        hilosToasts.toasts
          .get()
          .some((row) => row.message === 'Server deleted locale'),
      ).toBe(true)
    },
  )
  it.each(['enabled', 'country-default', 'empty-name-correction'] as const)(
    'keeps the server %s refusal and details without cascading',
    async (reason) => {
      const h = setup(),
        room = el('i18n-locale-delete-error')
      expect(room.querySelector('.invisible')).not.toBeNull()
      expect(el('i18n-locale-delete-window').textContent).toContain(
        'name overrides for this locale first; deletion never removes them.',
      )
      click('i18n-locale-delete-confirm')
      await settle(() => h.refuse(0, `Cannot delete: ${reason}`))
      expect(el('i18n-locale-delete-error')).toBe(room)
      expect(room.textContent).toContain(`Cannot delete: ${reason}`)
      expect(el<HTMLButtonElement>('i18n-locale-delete-confirm').disabled).toBe(
        false,
      )
      click('hilos-action-error-details')
      expect(document.body.textContent).toContain('The dependency appeared')
    },
  )
  it.each(['row', 'language', 'country', 'locale'] as const)(
    'keeps an idle dialog and refuses a missing %s coordinate',
    (gone) => {
      const h = setup()
      h.source(
        gone === 'row'
          ? null
          : {
              ...target,
              ...(gone === 'language'
                ? { languageId: 13 }
                : gone === 'country'
                  ? { countryId: 102 }
                  : { localeId: 19102 }),
            },
      )
      expect(el('i18n-locale-delete-notice').textContent).toContain(
        'Deleted elsewhere',
      )
      click('i18n-locale-delete-confirm')
      expect(h.calls).toEqual([])
      h.source(target)
      expect(el('i18n-locale-delete-notice').textContent).toContain(
        'Deleted elsewhere',
      )
      expect(el<HTMLButtonElement>('i18n-locale-delete-confirm').disabled).toBe(
        true,
      )
      click('i18n-locale-delete-cancel')
      expect(el('modal')).toBeNull()
    },
  )
  it.each([{ nativeName: 'New label' }, { countryLabel: 'New country' }])(
    'disables the button with a conflict on an in-place label change, and a returned label does not revive it (%o)',
    (changed) => {
      const h = setup()
      h.source({ ...target, ...changed })
      expect(
        el('i18n-locale-delete-window')
          .closest('[role="dialog"]')
          ?.getAttribute('aria-label'),
      ).toContain('Українська in United Kingdom')
      expect(el('i18n-locale-delete-notice').textContent).toContain(
        HILOS_I18N_LOCALE_DELETE_COPY.changed,
      )
      expect(el<HTMLButtonElement>('i18n-locale-delete-confirm').disabled).toBe(
        true,
      )
      expect(el('i18n-locale-delete-confirm').textContent).toContain(
        HILOS_I18N_LOCALE_DELETE_COPY.confirm,
      )
      click('i18n-locale-delete-confirm')
      expect(h.calls).toEqual([])
      h.source(target)
      expect(el('i18n-locale-delete-notice').textContent).toContain(
        HILOS_I18N_LOCALE_DELETE_COPY.changed,
      )
      expect(el<HTMLButtonElement>('i18n-locale-delete-confirm').disabled).toBe(
        true,
      )
      h.source(null)
      expect(el('i18n-locale-delete-notice').textContent).toContain(
        'Deleted elsewhere',
      )
      expect(el<HTMLButtonElement>('i18n-locale-delete-cancel').disabled).toBe(
        false,
      )
    },
  )
  it('retains refusal when its source vanished and follows live viewer mode', async () => {
    const h = setup(true)
    click('i18n-locale-delete-confirm')
    expect(h.calls).toEqual([])
    h.viewer(false)
    click('i18n-locale-delete-confirm')
    h.source(null)
    await settle(() => h.refuse(0, 'Locale no longer exists'))
    expect(el('i18n-locale-delete-error').textContent).toContain(
      'Locale no longer exists',
    )
    expect(el<HTMLButtonElement>('i18n-locale-delete-confirm').disabled).toBe(
      true,
    )
    expect(el<HTMLButtonElement>('i18n-locale-delete-cancel').disabled).toBe(
      false,
    )
  })
  it('ignores late success after teardown so a new dialog stays open', async () => {
    const h = setup()
    click('i18n-locale-delete-confirm')
    // The opener's unmount disposes its window along with the view.
    h.view.unmount()
    h.remove.dispose()
    setup()
    await settle(() => h.succeed())
    expect(el('i18n-locale-delete-window')).not.toBeNull()
  })
})
