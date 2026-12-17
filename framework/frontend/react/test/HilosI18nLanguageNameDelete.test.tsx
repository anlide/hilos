import { useState } from 'react'
import { act, fireEvent } from '@testing-library/react'
import { describe, expect, it, onTestFinished } from 'vitest'
import {
  HILOS_I18N_LANGUAGE_NAME_DELETE_COPY,
  createHilosI18nLanguageNameDeleteWindow,
  type HilosI18nLanguageCard,
  type HilosI18nLanguageNameDeleteTarget,
  type HilosI18nNameRow,
} from '@hilos/core/admin/i18n'
import {
  createSignal,
  hilosToasts,
  type TableViewportController,
} from '@hilos/core/base'
import { HilosI18nLanguageNameDelete } from '../src/admin/i18n/details/HilosI18nLanguageNameDelete.js'
import { HilosAdminViewModeContext } from '../src/hilosLookOnly.js'
import { harness, el, click, settle } from './hilosI18nHarness.js'
import { nameRow } from './hilosI18nDetailsHarness.js'

const base: HilosI18nLanguageNameDeleteTarget = {
  kind: 'base',
  inLanguageId: 11,
  nameId: 301,
  languageId: 19,
  languageCode: 'uk',
  languageNativeName: 'Українська',
  inLanguageCode: 'en',
  inLanguageNativeName: 'English',
  expectedName: 'Ukrainian',
}
function setup(
  kind: 'base' | 'override' = 'base',
  empty = false,
  viewer = false,
) {
  const h = harness()
  const initial: HilosI18nLanguageNameDeleteTarget =
    kind === 'base'
      ? { ...base, expectedName: empty ? '' : base.expectedName }
      : {
          ...base,
          kind,
          localeId: empty ? 502 : 501,
          nameId: empty ? 402 : 401,
          localeCode: empty ? 'en-US' : 'en-GB',
          expectedName: empty ? '' : 'Correction',
        }
  // The names page's window over a scripted table focus and card.
  const opened = empty ? { ...nameRow, name: '' } : nameRow
  const focusedRow = createSignal<HilosI18nNameRow | undefined>(undefined)
  const controller = {
    focusedRow,
    focusRow(): HilosI18nNameRow {
      focusedRow.set(opened)
      return opened
    },
    releaseFocus: () => focusedRow.set(undefined),
  } as unknown as TableViewportController<HilosI18nNameRow>
  const remove = createHilosI18nLanguageNameDeleteWindow(
    h.context,
    controller,
    createSignal<HilosI18nLanguageCard | null>({
      languageId: 19,
      code: 'uk',
      nativeName: 'Українська',
    } as HilosI18nLanguageCard),
  )
  remove.start()
  onTestFinished(() => remove.dispose())
  remove.open(
    opened.rowKey,
    initial.kind === 'override' ? initial.localeId : undefined,
  )
  let setViewer: (viewer: boolean) => void = () => {}
  function Test() {
    const [mode, updateViewer] = useState(viewer)
    setViewer = updateViewer
    return (
      <HilosAdminViewModeContext.Provider value={mode}>
        <HilosI18nLanguageNameDelete remove={remove} context={h.context} />
      </HilosAdminViewModeContext.Provider>
    )
  }
  const view = h.mount(<Test />)
  return {
    ...h,
    view,
    remove,
    source: (row: HilosI18nNameRow | null) =>
      act(() => focusedRow.set(row ?? undefined)),
    viewer: (value: boolean) => act(() => setViewer(value)),
    initial,
  }
}

describe('React language name deletion', () => {
  it.each(['base', 'override'] as const)(
    'freezes the %s text, shows its scope and waits for ack past its own echo',
    async (kind) => {
      const h = setup(kind)
      expect(document.activeElement?.getAttribute('role')).toBe('dialog')
      expect(el('i18n-language-name-delete-window').textContent).toContain(
        kind === 'base'
          ? 'All locale corrections'
          : 'Only this locale correction',
      )
      // A correction falls back to the live base name; an edit of it is not
      // what this window confirms.
      if (kind === 'override') {
        h.source({ ...nameRow, name: 'New base' })
        expect(el('i18n-language-name-delete-window').textContent).toContain(
          'New base',
        )
      }
      click('i18n-language-name-delete-confirm')
      click('i18n-language-name-delete-confirm')
      expect(h.calls).toHaveLength(1)
      expect(h.calls[0]).toMatchObject({
        action:
          kind === 'base'
            ? 'hilos_i18n_language_name_delete'
            : 'hilos_i18n_language_name_override_delete',
        payload: {
          languageId: 19,
          inLanguageId: 11,
          nameId: kind === 'override' ? 401 : 301,
          expectedName: h.initial.expectedName,
          ...(kind === 'override' ? { localeId: 501 } : {}),
        },
      })
      h.source(null)
      click('modal-close')
      fireEvent.keyDown(el('modal'), { key: 'Escape' })
      click('modal')
      expect(
        el<HTMLButtonElement>('i18n-language-name-delete-cancel').disabled,
      ).toBe(true)
      expect(el('i18n-language-name-delete-window')).not.toBeNull()
      expect(
        el<HTMLButtonElement>('i18n-language-name-delete-confirm').disabled,
      ).toBe(false)
      expect(el('i18n-language-name-delete-notice')).toBeNull()
      await settle(() => h.succeed(0, 'Server named this deletion'))
      expect(el('modal')).toBeNull()
      expect(
        hilosToasts.toasts
          .get()
          .some((row) => row.message === 'Server named this deletion'),
      ).toBe(true)
    },
  )
  it.each(['base', 'override'] as const)(
    'dispatches an empty %s value literally',
    async (kind) => {
      const h = setup(kind, true)
      expect(document.body.textContent).toContain(
        'A saved empty string, not an absent name.',
      )
      click('i18n-language-name-delete-confirm')
      expect(h.calls[0]?.payload).toMatchObject({ expectedName: '' })
      await settle(() => h.succeed())
    },
  )
  it.each(['base', 'override', 'row', 'coordinate'] as const)(
    'holds the confirmation when its %s disappears',
    (gone) => {
      const h = setup('override')
      h.source(
        gone === 'row'
          ? null
          : gone === 'base'
            ? { ...nameRow, nameId: null, name: null }
            : gone === 'coordinate'
              ? { ...nameRow, inLanguageId: 13, rowKey: '13', code: 'fr' }
              : { ...nameRow, corrections: [] },
      )
      expect(el('i18n-language-name-delete-notice').textContent).toContain(
        'no longer exists',
      )
      expect(
        el<HTMLButtonElement>('i18n-language-name-delete-confirm').disabled,
      ).toBe(true)
      click('i18n-language-name-delete-confirm')
      expect(h.calls).toEqual([])
      h.source(nameRow)
      expect(el('i18n-language-name-delete-notice').textContent).toContain(
        'no longer exists',
      )
      expect(
        el<HTMLButtonElement>('i18n-language-name-delete-confirm').disabled,
      ).toBe(true)
      click('i18n-language-name-delete-cancel')
      expect(el('modal')).toBeNull()
    },
  )
  it.each(['base', 'override'] as const)(
    'disables the button with a conflict when the %s text changes in place, and a returned text does not revive it',
    (kind) => {
      const h = setup(kind)
      h.source(
        kind === 'base'
          ? { ...nameRow, name: 'Edited elsewhere' }
          : {
              ...nameRow,
              corrections: nameRow.corrections.map((item) =>
                item.localeId === 501
                  ? { ...item, name: 'Edited elsewhere' }
                  : item,
              ),
            },
      )
      expect(el('i18n-language-name-delete-notice').textContent).toContain(
        HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.changed,
      )
      expect(
        el<HTMLButtonElement>('i18n-language-name-delete-confirm').disabled,
      ).toBe(true)
      expect(el('i18n-language-name-delete-confirm').textContent).toContain(
        kind === 'base'
          ? HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.delete
          : HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.remove,
      )
      click('i18n-language-name-delete-confirm')
      expect(h.calls).toEqual([])
      h.source(nameRow)
      expect(el('i18n-language-name-delete-notice').textContent).toContain(
        HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.changed,
      )
      expect(
        el<HTMLButtonElement>('i18n-language-name-delete-confirm').disabled,
      ).toBe(true)
      h.source(null)
      expect(el('i18n-language-name-delete-notice').textContent).toContain(
        'no longer exists',
      )
      expect(
        el<HTMLButtonElement>('i18n-language-name-delete-cancel').disabled,
      ).toBe(false)
    },
  )
  it('keeps a changed-name refusal and details in the same reserved row', async () => {
    const h = setup(),
      room = el('i18n-language-name-delete-error')
    click('i18n-language-name-delete-confirm')
    await settle(() => h.refuse(0, 'The name changed. Confirm again.'))
    expect(el('i18n-language-name-delete-error')).toBe(room)
    expect(room.textContent).toContain('The name changed')
    click('hilos-action-error-details')
    expect(document.body.textContent).toContain('The dependency appeared')
    expect(el('i18n-language-name-delete-window')).not.toBeNull()
  })
  it('responds to live viewer mode and ignores success after its opener unmounts', async () => {
    const h = setup('base', false, true)
    click('i18n-language-name-delete-confirm')
    expect(h.calls).toEqual([])
    h.viewer(false)
    click('i18n-language-name-delete-confirm')
    // The opener's unmount disposes its window along with the view.
    h.view.unmount()
    h.remove.dispose()
    const next = setup()
    await settle(() => h.succeed())
    expect(el('i18n-language-name-delete-window')).not.toBeNull()
    next.viewer(true)
    expect(
      el<HTMLButtonElement>('i18n-language-name-delete-confirm').disabled,
    ).toBe(true)
  })
})
