import { mount, type VueWrapper } from '@vue/test-utils'
import {
  ActionError,
  createSignal,
  HilosPages,
  hilosToasts,
  ScopeManager,
  type ActionHandle,
  type ActionLifecycle,
  type ActionResult,
  type TableViewportController,
} from '@hilos/core/base'
import {
  HILOS_I18N_LANGUAGE_NAME_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_NAME_OVERRIDE_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_NAME_DELETE_COPY,
  createHilosI18nLanguageNameDeleteWindow,
  type HilosI18nLanguageCard,
  type HilosI18nLanguageContext,
  type HilosI18nNameRow,
  type HilosI18nLanguageNameDeleteTarget,
} from '@hilos/core/admin/i18n'
import { afterEach, describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'

import { hilosAdminViewModeKey } from '../../../hilosAdminViewMode.js'
import HilosI18nLanguageNameDelete from './HilosI18nLanguageNameDelete.vue'

const row: HilosI18nNameRow = {
  inLanguageId: 47,
  nameId: 301,
  rowKey: '47',
  code: 'qw',
  nativeName: 'Writing',
  name: 'Base name',
  corrections: [
    {
      localeId: 501,
      nameId: 401,
      countryId: 101,
      localeCode: 'qw-GB',
      countryCode: 'gb',
      countryName: 'United Kingdom',
      name: 'Correction',
    },
    {
      localeId: 502,
      nameId: 402,
      countryId: 102,
      localeCode: 'qw-US',
      countryCode: 'us',
      countryName: 'United States',
      name: '',
    },
  ],
}
const baseTarget: HilosI18nLanguageNameDeleteTarget = {
  kind: 'base',
  inLanguageId: 47,
  nameId: 301,
  languageId: 54,
  languageCode: 'qv',
  languageNativeName: 'Target',
  inLanguageCode: 'qw',
  inLanguageNativeName: 'Writing',
  expectedName: 'Base name',
}

interface Dispatch {
  action: string
  payload: unknown
  loading: ReturnType<typeof createSignal<boolean>>
  settle: (result: ActionResult) => void
  refuse: (failure: ActionError) => void
}

const subject = {
  languageId: 54,
  code: 'qv',
  nativeName: 'Target',
} as HilosI18nLanguageCard

const mounted: VueWrapper[] = []
const disposers: Array<() => void> = []
afterEach(() => {
  for (const view of mounted) view.unmount()
  mounted.length = 0
  for (const dispose of disposers.splice(0)) dispose()
  hilosToasts.clear()
})

/** The real core window over a scripted table focus and card; only the dispatcher is scripted. */
function harness(
  initial: HilosI18nLanguageNameDeleteTarget = baseTarget,
  viewMode = false,
  opened: HilosI18nNameRow = row,
) {
  const focusedRow = createSignal<HilosI18nNameRow | undefined>(undefined)
  const controller = {
    focusedRow,
    focusRow(): HilosI18nNameRow {
      focusedRow.set(opened)
      return opened
    },
    releaseFocus: () => focusedRow.set(undefined),
  } as unknown as TableViewportController<HilosI18nNameRow>
  const source = {
    /**
     * Stand the focused names row as it is now, or drop it.
     *
     * @param next The row, null when it is gone.
     */
    set: (next: HilosI18nNameRow | null) => focusedRow.set(next ?? undefined),
  }
  const viewer = ref(viewMode)
  const dispatched: Dispatch[] = []
  const actions = {
    dispatch(action: string, payload: unknown): ActionHandle {
      let settle: Dispatch['settle'] = () => {}
      let refuse: Dispatch['refuse'] = () => {}
      const done = new Promise<ActionResult>((resolve, reject) => {
        settle = resolve
        refuse = reject
      })
      const loading = createSignal(false)
      dispatched.push({ action, payload, loading, settle, refuse })
      return { requestId: String(dispatched.length), loading, done }
    },
  } as ActionLifecycle
  const context = { actions } as HilosI18nLanguageContext
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.I18N_LANGUAGE_NAMES)
  const remove = createHilosI18nLanguageNameDeleteWindow(
    { ...context, scopes },
    controller,
    createSignal<HilosI18nLanguageCard | null>(subject),
  )
  remove.start()
  disposers.push(() => remove.dispose())
  remove.open(
    opened.rowKey,
    initial.kind === 'override' ? initial.localeId : undefined,
  )
  const view = mount(
    defineComponent({
      setup: () => () => h(HilosI18nLanguageNameDelete, { remove, context }),
    }),
    {
      attachTo: document.body,
      global: { provide: { [hilosAdminViewModeKey as symbol]: viewer } },
    },
  )
  mounted.push(view)
  return {
    view,
    source,
    remove,
    scopes,
    open: () => remove.openState.get(),
    viewer,
    dispatched,
  }
}

function control(id: string): HTMLButtonElement {
  return document.querySelector(`[data-id="i18n-language-name-delete-${id}"]`)!
}

async function settled(): Promise<void> {
  await nextTick()
  await nextTick()
  await nextTick()
}

describe('HilosI18nLanguageNameDelete', () => {
  it('does not close a new page confirmation when an earlier request succeeds', async () => {
    const s = harness()
    await settled()
    control('confirm').click()
    s.scopes.openPage(HilosPages.I18N_LANGUAGE_NAMES)
    await settled()
    expect(s.open()).toBe(false)
    expect(s.remove.open(row.rowKey)).toBe(true)
    s.dispatched[0]!.settle({})
    await settled()
    expect(s.open()).toBe(true)
    expect(control('confirm').disabled).toBe(false)
  })

  it.each(['base', 'override'] as const)(
    'freezes the %s target, blocks closing while busy, and closes on tracked success',
    async (kind) => {
      const target: HilosI18nLanguageNameDeleteTarget =
        kind === 'base'
          ? baseTarget
          : {
              ...baseTarget,
              kind,
              localeId: 501,
              nameId: 401,
              localeCode: 'qw-GB',
              expectedName: 'Correction',
            }
      const s = harness(target)
      await settled()
      expect(document.activeElement?.getAttribute('role')).toBe('dialog')
      expect(document.body.textContent).toContain(
        kind === 'base'
          ? HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.cascade
          : HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.overrideBody,
      )
      expect(document.body.textContent).toContain('Target')
      expect(document.body.textContent).toContain('Writing (qw)')
      expect(document.body.textContent).toContain(target.expectedName)
      // A correction falls back to the live base name; an edit of it is not
      // what this window confirms.
      if (kind === 'override') {
        s.source.set({ ...row, name: 'New base' })
        await settled()
        expect(document.body.textContent).toContain('New base')
      }
      control('confirm').click()
      await settled()
      expect(s.dispatched).toHaveLength(1)
      expect(s.dispatched[0]).toMatchObject({
        action:
          kind === 'base'
            ? HILOS_I18N_LANGUAGE_NAME_DELETE_ACTION
            : HILOS_I18N_LANGUAGE_NAME_OVERRIDE_DELETE_ACTION,
        payload: {
          languageId: 54,
          inLanguageId: 47,
          nameId: target.nameId,
          expectedName: target.expectedName,
          ...(kind === 'override' ? { localeId: 501 } : {}),
        },
      })
      expect(control('confirm').getAttribute('aria-disabled')).toBe('true')
      expect(control('cancel').disabled).toBe(true)
      control('confirm').click()
      control('cancel').click()
      document
        .querySelector<HTMLButtonElement>('[data-id="modal-close"]')
        ?.click()
      document
        .querySelector<HTMLElement>('[data-id="modal"]')!
        .dispatchEvent(
          new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        )
      document.querySelector<HTMLElement>('[data-id="modal"]')!.click()
      s.source.set(null)
      s.dispatched[0]!.loading.set(true)
      await settled()
      expect(s.open()).toBe(true)
      expect(control('confirm').getAttribute('aria-busy')).toBe('true')
      expect(control('confirm').disabled).toBe(false)
      expect(control('notice-idle')).not.toBeNull()
      expect(s.dispatched).toHaveLength(1)
      const message =
        kind === 'base'
          ? 'Language name deleted.'
          : 'Locale correction removed.'
      s.dispatched[0]!.settle({ message })
      await settled()
      expect(s.open()).toBe(false)
      expect(
        hilosToasts.toasts.get().some((toast) => toast.message === message),
      ).toBe(true)
    },
  )

  it.each(['base', 'override'] as const)(
    'shows and dispatches a saved empty %s value literally',
    async (kind) => {
      const target: HilosI18nLanguageNameDeleteTarget =
        kind === 'base'
          ? { ...baseTarget, expectedName: '' }
          : {
              ...baseTarget,
              kind,
              localeId: 502,
              nameId: 402,
              localeCode: 'qw-US',
              expectedName: '',
            }
      const s = harness(target, false, { ...row, name: '' })
      await settled()
      expect(document.body.textContent).toContain('Empty value')
      expect(document.body.textContent).toContain(
        HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.emptyDescription,
      )
      expect(control('confirm').disabled).toBe(false)
      control('confirm').click()
      expect(s.dispatched[0]!.payload).toMatchObject({ expectedName: '' })
      s.dispatched[0]!.settle({})
      await settled()
    },
  )

  it.each(['fail', 'timeout', 'disconnected'] as const)(
    'keeps a %s refusal and its details in the reserved row',
    async (outcome) => {
      const s = harness()
      await settled()
      const room = control('error')
      control('confirm').click()
      s.dispatched[0]!.refuse(
        new ActionError(
          HILOS_I18N_LANGUAGE_NAME_DELETE_ACTION,
          outcome,
          'The name changed. Close this window and confirm again.',
          'LanguageNameChanged',
          'A newer name was saved.',
        ),
      )
      await settled()
      expect(s.open()).toBe(true)
      expect(control('error')).toBe(room)
      expect(room.textContent).toContain(
        outcome === 'fail'
          ? 'The name changed.'
          : outcome === 'timeout'
            ? 'timed out'
            : 'connection dropped',
      )
      document
        .querySelector<HTMLButtonElement>(
          '[data-id="hilos-action-error-details"]',
        )!
        .click()
      await settled()
      expect(document.body.textContent).toContain('A newer name was saved.')
      expect(control('confirm').disabled).toBe(false)
    },
  )

  it.each(['base', 'override', 'row', 'coordinate'] as const)(
    'keeps the window and blocks confirmation when the %s disappears',
    async (missing) => {
      const s = harness({
        ...baseTarget,
        kind: 'override',
        localeId: 501,
        nameId: 401,
        localeCode: 'qw-GB',
        expectedName: 'Correction',
      })
      await settled()
      s.source.set(
        missing === 'row'
          ? null
          : missing === 'base'
            ? { ...row, nameId: null, name: null }
            : missing === 'coordinate'
              ? { ...row, inLanguageId: 11, rowKey: '11', code: 'en' }
              : { ...row, corrections: [] },
      )
      await settled()
      expect(s.open()).toBe(true)
      expect(document.body.textContent).toContain('The name no longer exists.')
      expect(control('confirm').disabled).toBe(true)
      control('confirm').click()
      expect(s.dispatched).toHaveLength(0)
      s.source.set(row)
      await settled()
      expect(document.body.textContent).toContain('The name no longer exists.')
      expect(control('confirm').disabled).toBe(true)
      control('cancel').click()
      await settled()
      expect(s.open()).toBe(false)
    },
  )

  it.each(['base', 'override'] as const)(
    'disables the button with a conflict when the %s text changes in place, and a returned text does not revive it',
    async (kind) => {
      const s = harness(
        kind === 'base'
          ? baseTarget
          : {
              ...baseTarget,
              kind,
              localeId: 501,
              nameId: 401,
              localeCode: 'qw-GB',
              expectedName: 'Correction',
            },
      )
      await settled()
      s.source.set(
        kind === 'base'
          ? { ...row, name: 'Edited elsewhere' }
          : {
              ...row,
              corrections: row.corrections.map((item) =>
                item.localeId === 501
                  ? { ...item, name: 'Edited elsewhere' }
                  : item,
              ),
            },
      )
      await settled()
      const notice = control('notice')
      expect(notice.textContent).toContain(
        HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.changed,
      )
      expect(control('confirm').disabled).toBe(true)
      expect(control('confirm').textContent).toContain(
        kind === 'base'
          ? HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.delete
          : HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.remove,
      )
      control('confirm').click()
      expect(s.dispatched).toHaveLength(0)
      s.source.set(row)
      await settled()
      expect(notice.textContent).toContain(
        HILOS_I18N_LANGUAGE_NAME_DELETE_COPY.changed,
      )
      expect(control('confirm').disabled).toBe(true)
      s.source.set(null)
      await settled()
      expect(notice.textContent).toContain('The name no longer exists.')
      expect(control('cancel').disabled).toBe(false)
      expect(s.open()).toBe(true)
    },
  )

  it.each(['cancel', 'escape', 'backdrop'] as const)(
    'closes by %s without writing',
    async (way) => {
      const s = harness()
      await settled()
      if (way === 'cancel') control('cancel').click()
      else if (way === 'escape')
        document
          .querySelector<HTMLElement>('[data-id="modal"]')!
          .dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
          )
      else document.querySelector<HTMLElement>('[data-id="modal"]')!.click()
      await settled()
      expect(s.open()).toBe(false)
      expect(s.dispatched).toHaveLength(0)
    },
  )

  it('disables confirmation for a viewer, including a live mode change', async () => {
    const s = harness(baseTarget, true)
    await settled()
    expect(control('confirm').disabled).toBe(true)
    expect(control('cancel').disabled).toBe(false)
    control('confirm').click()
    expect(s.dispatched).toHaveLength(0)
    s.viewer.value = false
    await settled()
    expect(control('confirm').disabled).toBe(false)
    s.viewer.value = true
    await settled()
    expect(control('confirm').disabled).toBe(true)
  })
})
