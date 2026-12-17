import { act, fireEvent } from '@testing-library/react'
import { describe, expect, it, onTestFinished, vi } from 'vitest'
import {
  computedSignal,
  createSignal,
  hilosSignalRowEditSource,
} from '@hilos/core/base'
import {
  HILOS_I18N_COUNTRY_DELETE_ACTION,
  HILOS_I18N_COUNTRY_ROW_DELETE_ACTION,
  type HilosI18nCountryRow,
  HILOS_I18N_COUNTRY_DELETE_COPY,
  createHilosI18nCountryDelete,
  createHilosI18nCountryDeleteWindow,
  hilosI18nCountryDeleteFromRow,
  createHilosI18nCountryRowDelete,
} from '@hilos/core/admin/i18n'
import { HilosI18nCountryDelete } from '../src/admin/i18n/details/HilosI18nCountryDelete.js'
import { HilosAdminViewModeContext } from '../src/hilosLookOnly.js'
import { useSignal } from '../src/useSignal.js'
import { harness, country, el, click, settle } from './hilosI18nHarness.js'

type DeleteAction =
  | typeof HILOS_I18N_COUNTRY_DELETE_ACTION
  | typeof HILOS_I18N_COUNTRY_ROW_DELETE_ACTION
function setup(
  actionName: DeleteAction = HILOS_I18N_COUNTRY_DELETE_ACTION,
  viewer = false,
) {
  const h = harness()
  const source = createSignal<HilosI18nCountryRow | null>(country),
    locked = createSignal(viewer)
  const deleted = vi.fn()
  const { deleteCountry } =
    actionName === HILOS_I18N_COUNTRY_DELETE_ACTION
      ? createHilosI18nCountryDelete(h.context)
      : createHilosI18nCountryRowDelete(h.context)
  // The opener's window over the row as it stands; the view only draws it.
  const remove = createHilosI18nCountryDeleteWindow(
    h.context,
    hilosSignalRowEditSource(
      computedSignal(
        () => hilosI18nCountryDeleteFromRow(source.get()) ?? undefined,
      ),
    ),
    deleted,
  )
  remove.start()
  onTestFinished(() => remove.dispose())
  remove.open()
  function Surface() {
    const viewOnly = useSignal(locked)
    return (
      <HilosAdminViewModeContext.Provider value={viewOnly}>
        <HilosI18nCountryDelete remove={remove} deleteCountry={deleteCountry} />
      </HilosAdminViewModeContext.Provider>
    )
  }
  const view = h.mount(<Surface />)
  return { ...h, source, remove, locked, deleted, view }
}

describe('React country deletion', () => {
  it.each([
    HILOS_I18N_COUNTRY_DELETE_ACTION,
    HILOS_I18N_COUNTRY_ROW_DELETE_ACTION,
  ] as const)(
    'fixes target and keeps %s pending through its own deletion echo',
    async (actionName) => {
      const h = setup(actionName)
      expect(document.activeElement?.getAttribute('role')).toBe('dialog')
      expect(el('modal').textContent).toContain('Delete country · Guernsey')
      click('i18n-country-delete-confirm')
      click('i18n-country-delete-confirm')
      expect(h.calls).toHaveLength(1)
      expect(h.calls[0]).toMatchObject({
        action: actionName,
        payload: { countryId: 143 },
      })
      expect(el<HTMLButtonElement>('i18n-country-delete-cancel').disabled).toBe(
        true,
      )
      click('modal-close')
      fireEvent.keyDown(el('modal'), { key: 'Escape' })
      act(() => h.source.set(null))
      expect(el('modal')).not.toBeNull()
      expect(
        el<HTMLButtonElement>('i18n-country-delete-confirm').disabled,
      ).toBe(false)
      expect(el('i18n-country-delete-notice')?.textContent ?? '').not.toContain(
        'Deleted elsewhere',
      )
      expect(h.deleted).not.toHaveBeenCalled()
      await settle(() => h.succeed())
      expect(el('modal')).toBeNull()
      expect(h.deleted).toHaveBeenCalledOnce()
    },
  )
  it('lets the server judge a newly appeared dependency and preserves the error room', async () => {
    const h = setup()
    const room = el('i18n-country-delete-error')
    act(() =>
      h.source.set({ ...country, canDelete: false, deleteReason: 'locales' }),
    )
    expect(el<HTMLButtonElement>('i18n-country-delete-confirm').disabled).toBe(
      false,
    )
    click('i18n-country-delete-confirm')
    await settle(() => h.refuse(0, "Country 'gg' has locales"))
    expect(el('i18n-country-delete-error')).toBe(room)
    expect(room.textContent).toContain("Country 'gg' has locales")
    expect(el('modal')).not.toBeNull()
    expect(h.deleted).not.toHaveBeenCalled()
  })
  it('keeps an idle vanished source visible and sends nothing', () => {
    const h = setup()
    act(() => h.source.set(null))
    expect(el('i18n-country-delete-notice').textContent).toContain(
      'Deleted elsewhere.',
    )
    expect(el<HTMLButtonElement>('i18n-country-delete-confirm').disabled).toBe(
      true,
    )
    click('i18n-country-delete-confirm')
    expect(h.calls).toEqual([])
    act(() => h.source.set(country))
    expect(el('i18n-country-delete-notice').textContent).toContain(
      'Deleted elsewhere.',
    )
    expect(el<HTMLButtonElement>('i18n-country-delete-confirm').disabled).toBe(
      true,
    )
    click('i18n-country-delete-cancel')
    expect(el('modal')).toBeNull()
  })
  it('disables the button with a conflict on an in-place rename, and a returned name does not revive it', () => {
    const h = setup()
    act(() => h.source.set({ ...country, name: 'Changed elsewhere' }))
    expect(el('i18n-country-delete-notice').textContent).toContain(
      HILOS_I18N_COUNTRY_DELETE_COPY.changed,
    )
    expect(el<HTMLButtonElement>('i18n-country-delete-confirm').disabled).toBe(
      true,
    )
    expect(el('i18n-country-delete-confirm').textContent).toContain(
      HILOS_I18N_COUNTRY_DELETE_COPY.confirm,
    )
    click('i18n-country-delete-confirm')
    expect(h.calls).toEqual([])
    act(() => h.source.set(country))
    expect(el('i18n-country-delete-notice').textContent).toContain(
      HILOS_I18N_COUNTRY_DELETE_COPY.changed,
    )
    expect(el<HTMLButtonElement>('i18n-country-delete-confirm').disabled).toBe(
      true,
    )
    act(() => h.source.set(null))
    expect(el('i18n-country-delete-notice').textContent).toContain(
      'Deleted elsewhere.',
    )
    expect(el<HTMLButtonElement>('i18n-country-delete-cancel').disabled).toBe(
      false,
    )
  })
  it('keeps a refusal after the pending source vanished', async () => {
    const h = setup()
    click('i18n-country-delete-confirm')
    act(() => h.source.set(null))
    await settle(() => h.refuse())
    expect(el('i18n-country-delete-error').textContent).toContain(
      'Server refused',
    )
    expect(el('i18n-country-delete-notice').textContent).toContain(
      'Deleted elsewhere.',
    )
  })
  it('locks viewer confirmation, follows a live lock and retains Cancel', () => {
    const h = setup(undefined, true)
    expect(el<HTMLButtonElement>('i18n-country-delete-confirm').disabled).toBe(
      true,
    )
    click('i18n-country-delete-confirm')
    expect(h.calls).toEqual([])
    act(() => h.locked.set(false))
    expect(el<HTMLButtonElement>('i18n-country-delete-confirm').disabled).toBe(
      false,
    )
    act(() => h.locked.set(true))
    expect(el<HTMLButtonElement>('i18n-country-delete-confirm').disabled).toBe(
      true,
    )
    click('i18n-country-delete-cancel')
    expect(el('modal')).toBeNull()
  })
  it('ignores late success after its opener unmounts', async () => {
    const h = setup()
    click('i18n-country-delete-confirm')
    // The opener's unmount disposes its window along with the view.
    h.view.unmount()
    h.remove.dispose()
    await settle(() => h.succeed())
    expect(h.deleted).not.toHaveBeenCalled()
  })
})
