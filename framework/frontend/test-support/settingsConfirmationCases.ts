import type { HilosSettingsContext } from '@hilos/core/admin/settings'
import { HilosPages, hilosToasts } from '@hilos/core/base'
import type * as Vitest from 'vitest'

interface SettingFixture {
  key: string
  valueSource: string
  value: string
  overrideValue: string | null
  defaultValue: string | null
}

type Outcome = 'success' | 'fail'

interface SettingsConfirmationView {
  readonly root: HTMLElement
  readonly dialogRoot: HTMLElement
  readonly context: HilosSettingsContext
  readonly focus: readonly string[]
  readonly sent: readonly {
    action: string
    payload: Record<string, unknown>
    requestId?: string
  }[]
  pushUpdate(row: SettingFixture): void
  pushRemove(key: string): void
  answer(outcome: Outcome, requestId?: string): void
  run(operation: () => void): Promise<void>
}

const CUSTOM = {
  key: 'site_name',
  valueSource: 'override',
  value: 'Mine',
  overrideValue: 'Mine',
  defaultValue: 'Hilos',
} satisfies SettingFixture

const ORPHAN = {
  key: 'legacy',
  valueSource: 'orphan',
  value: 'Old value',
  overrideValue: 'Old value',
  defaultValue: null,
} satisfies SettingFixture

function part(root: HTMLElement, id: string): HTMLElement | null {
  return root.querySelector(`[data-id="${id}"]`)
}

function button(root: HTMLElement, id: string): HTMLButtonElement {
  return root.querySelector<HTMLButtonElement>(`[data-id="${id}"]`)!
}

function rowControl(
  root: HTMLElement,
  kind: 'delete' | 'edit' | 'reset',
  key: string,
): HTMLButtonElement {
  return root.querySelector<HTMLButtonElement>(
    `table [data-id="hilos-settings-${kind}-${key}"]`,
  )!
}

function cancelButton(root: HTMLElement): HTMLButtonElement {
  return Array.from(
    root.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
  ).find((button) => button.textContent?.trim() === 'Cancel')!
}

/**
 * Exercise the same confirmations against the real settings page in each SDK.
 *
 * @param runner The local Vitest instance.
 * @param mount The local backend fixture and view lifecycle.
 */
export function registerSettingsConfirmationCases(
  runner: Pick<typeof Vitest, 'expect' | 'it' | 'vi'>,
  mount: (rows: readonly SettingFixture[]) => Promise<SettingsConfirmationView>,
): void {
  const { expect, it, vi } = runner

  it('holds a deletion notice from opening and keeps it when the orphan returns', async () => {
    const { pushUpdate, sent, root, dialogRoot, run } = await mount([ORPHAN])

    await run(() => rowControl(root, 'delete', ORPHAN.key).click())
    const noticeSlot = part(dialogRoot, 'hilos-settings-delete-gone-slot')
    expect(noticeSlot?.getAttribute('role')).toBe('status')
    expect(noticeSlot?.getAttribute('aria-live')).toBe('polite')
    expect(part(dialogRoot, 'hilos-settings-delete-gone')).toBeNull()

    await run(() => pushUpdate({ ...ORPHAN, valueSource: 'default' }))
    expect(noticeSlot?.textContent).toContain('This setting no longer exists.')
    expect(part(dialogRoot, 'hilos-settings-delete-gone')?.parentElement).toBe(
      noticeSlot,
    )
    expect(button(dialogRoot, 'hilos-settings-delete-confirm').disabled).toBe(
      true,
    )
    expect(cancelButton(dialogRoot).disabled).toBe(false)

    await run(() => pushUpdate(ORPHAN))
    expect(part(dialogRoot, 'hilos-settings-delete-gone-slot')).toBe(noticeSlot)
    expect(button(dialogRoot, 'hilos-settings-delete-confirm').disabled).toBe(
      true,
    )
    button(dialogRoot, 'hilos-settings-delete-confirm').click()
    expect(sent).toEqual([])

    await run(() => cancelButton(dialogRoot).click())
    await run(() => rowControl(root, 'delete', ORPHAN.key).click())
    expect(part(dialogRoot, 'hilos-settings-delete-gone')).toBeNull()
    expect(button(dialogRoot, 'hilos-settings-delete-confirm').disabled).toBe(
      false,
    )
  })

  it('keeps focus and the busy deletion open through its own removal echo', async () => {
    const { pushRemove, sent, answer, focus, root, dialogRoot, run } =
      await mount([CUSTOM, ORPHAN])

    await run(() => rowControl(root, 'edit', CUSTOM.key).click())
    expect(part(dialogRoot, 'hilos-settings-edit-save')).not.toBeNull()
    await run(() => rowControl(root, 'delete', ORPHAN.key).click())
    expect(part(dialogRoot, 'hilos-settings-edit-save')).toBeNull()
    expect(focus).toEqual([CUSTOM.key, '', ORPHAN.key])

    await run(() => button(dialogRoot, 'hilos-settings-delete-confirm').click())
    expect(sent.map(({ action, payload }) => ({ action, payload }))).toEqual([
      { action: 'setting_delete', payload: { key: ORPHAN.key } },
    ])
    await run(() => pushRemove(ORPHAN.key))
    expect(part(dialogRoot, 'modal')?.textContent).toContain(ORPHAN.key)
    expect(part(dialogRoot, 'hilos-settings-delete-gone')).toBeNull()
    expect(
      button(dialogRoot, 'hilos-settings-delete-confirm').getAttribute(
        'aria-busy',
      ),
    ).toBe('true')
    expect(cancelButton(dialogRoot).disabled).toBe(true)
    await run(() => {
      cancelButton(dialogRoot).click()
      rowControl(root, 'edit', CUSTOM.key).click()
      rowControl(root, 'reset', CUSTOM.key).click()
    })
    expect(part(dialogRoot, 'hilos-settings-edit-save')).toBeNull()
    expect(part(dialogRoot, 'hilos-settings-reset-confirm')).toBeNull()
    expect(focus).toEqual([CUSTOM.key, '', ORPHAN.key])

    await run(() => answer('success'))
    expect(part(dialogRoot, 'modal')).toBeNull()
    expect(focus).toEqual([CUSTOM.key, '', ORPHAN.key, ''])
  })

  it('holds the shown value through a reset echo and observes it after refusal', async () => {
    const { pushUpdate, answer, root, dialogRoot, run } = await mount([CUSTOM])
    await run(() => rowControl(root, 'reset', CUSTOM.key).click())
    const noticeSlot = part(dialogRoot, 'hilos-settings-reset-gone-slot')
    expect(noticeSlot?.getAttribute('role')).toBe('status')
    expect(part(dialogRoot, 'hilos-settings-reset-gone')).toBeNull()

    const updated = {
      ...CUSTOM,
      value: 'New override',
      overrideValue: 'New override',
    }
    await run(() => pushUpdate(updated))
    expect(part(dialogRoot, 'hilos-settings-reset-now')?.textContent).toContain(
      'New override',
    )
    await run(() => {
      button(dialogRoot, 'hilos-settings-reset-confirm').click()
      pushUpdate({
        ...CUSTOM,
        valueSource: 'default',
        value: CUSTOM.defaultValue,
        overrideValue: null,
      })
    })

    expect(part(dialogRoot, 'hilos-settings-reset-now')?.textContent).toContain(
      'New override',
    )
    expect(part(dialogRoot, 'hilos-settings-reset-gone')).toBeNull()
    expect(
      button(dialogRoot, 'hilos-settings-reset-confirm').getAttribute(
        'aria-busy',
      ),
    ).toBe('true')
    expect(cancelButton(dialogRoot).disabled).toBe(true)

    await run(() => answer('fail'))
    expect(part(dialogRoot, 'hilos-settings-reset-now')?.textContent).toContain(
      'Hilos',
    )
    expect(part(dialogRoot, 'hilos-action-error')?.textContent).toContain(
      'The setting refused the reset.',
    )
    expect(noticeSlot?.textContent).toContain('Already reset elsewhere.')
    expect(cancelButton(dialogRoot).disabled).toBe(false)
    await run(() => pushUpdate(updated))
    expect(part(dialogRoot, 'hilos-settings-reset-now')?.textContent).toContain(
      'New override',
    )
    expect(part(dialogRoot, 'hilos-settings-reset-gone-slot')).toBe(noticeSlot)
    expect(noticeSlot?.textContent).toContain('Already reset elsewhere.')
    expect(button(dialogRoot, 'hilos-settings-reset-confirm').disabled).toBe(
      true,
    )
  })

  it.each([
    { kind: 'delete', row: ORPHAN, title: 'Delete', outcome: 'fail' },
    { kind: 'reset', row: CUSTOM, title: 'Reset', outcome: 'success' },
    { kind: 'reset', row: CUSTOM, title: 'Reset', outcome: 'fail' },
  ] as const)(
    'keeps a reopened $kind independent of a late $outcome',
    async ({ kind, row, title, outcome }) => {
      const { context, sent, answer, focus, root, dialogRoot, run } =
        await mount([row])
      const open = () => rowControl(root, kind, row.key).click()
      const confirm = () => button(dialogRoot, `hilos-settings-${kind}-confirm`)
      await run(open)
      await run(() => confirm().click())
      const firstRequest = sent[0].requestId!

      await run(() => context.scopes.openPage(HilosPages.SETTINGS))
      expect(part(dialogRoot, 'modal')).toBeNull()
      expect(focus).toEqual([row.key, ''])

      await run(open)
      expect(confirm().disabled).toBe(false)
      await run(() => confirm().click())
      expect(sent).toHaveLength(2)
      expect(sent[1].requestId).not.toBe(firstRequest)

      const toast = vi.spyOn(hilosToasts, 'push')
      try {
        await run(() => answer(outcome, firstRequest))
        expect(part(dialogRoot, 'modal')?.textContent).toContain(
          `${title} · ${row.key}`,
        )
        expect(confirm().getAttribute('aria-busy')).toBe('true')
        expect(part(dialogRoot, 'hilos-action-error')).toBeNull()
        expect(focus).toEqual([row.key, '', row.key])

        if (outcome === 'fail') {
          expect(toast).toHaveBeenCalledWith('The setting refused the reset.', {
            severity: 'error',
          })
        }
      } finally {
        toast.mockRestore()
      }

      await run(() => answer('success'))
      expect(part(dialogRoot, 'modal')).toBeNull()
      expect(focus).toEqual([row.key, '', row.key, ''])
    },
  )
}
