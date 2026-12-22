import { HILOS_COMMUNICATIONS_RESET_COPY } from '@hilos/core/admin/communications'
import { hilosToasts } from '@hilos/core/base'
import type * as Vitest from 'vitest'

type Runner = Pick<typeof Vitest, 'expect' | 'it' | 'vi'>

interface ResetView {
  readonly sent: readonly { requestId?: string }[]
  readonly focus?: readonly string[]
  run(operation: () => void): Promise<void>
  resetElsewhere(): void
  leave(): void
  revisit(): void
  answer(success: boolean, requestIndex?: number): void | Promise<void>
}

interface FieldResetView extends ResetView {
  readonly focus: readonly string[]
  restoreOverride(): void
  typeDraft(value: string): Promise<void>
  replaceContext(): Promise<void>
}

function part(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function button(id: string): HTMLButtonElement {
  return document.querySelector<HTMLButtonElement>(`[data-id="${id}"]`)!
}

function fieldButton(id: string): HTMLButtonElement {
  const control = document.querySelector<HTMLButtonElement>(
    `table [data-id="hilos-table-row-notifications.channel.sms.from"] [data-id="${id}"]`,
  )
  if (!control) throw new Error(`The SMS sender row has no ${id} button`)

  return control
}

function cancel(): HTMLButtonElement {
  return Array.from(
    document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
  ).find((element) => element.textContent?.trim() === 'Cancel')!
}

interface ResetSubject {
  readonly opener: string
  readonly prefix: string
  readonly notice: string
  readonly initial: string
  readonly fallback: string
  readonly refusal: string
}

const FRAME = {
  opener: 'hilos-channel-frame-reset',
  prefix: 'hilos-channel-frame-reset',
  notice: 'hilos-channel-frame-reset-state',
  initial: 'Override',
  fallback: 'Project',
  refusal: 'Frame refused.',
} satisfies ResetSubject

const FIELD = {
  opener: 'hilos-channel-field-reset-from',
  prefix: 'hilos-channel-reset',
  notice: 'hilos-channel-reset-gone',
  initial: '+1000',
  fallback: '+env',
  refusal: 'The channel refused the reset.',
} satisfies ResetSubject

function registerCases(
  { expect, it, vi }: Runner,
  subject: ResetSubject,
  mount: () => Promise<ResetView>,
): void {
  const confirm = `${subject.prefix}-confirm`
  const now = `${subject.prefix}-now`
  const error = 'hilos-action-error'
  const opener = () =>
    subject === FIELD ? fieldButton(subject.opener) : button(subject.opener)

  it.each([true, false])(
    'holds the confirmed value through its own echo (success: %s)',
    async (success) => {
      const view = await mount()
      await view.run(() => opener().click())
      const slot = part(`${subject.notice}-slot`)
      expect(slot?.getAttribute('role')).toBe('status')
      expect(part(subject.notice)).toBeNull()

      await view.run(() => button(confirm).click())
      expect(view.sent).toHaveLength(1)
      await view.run(view.resetElsewhere)
      expect(part(now)?.textContent?.trim()).toBe(subject.initial)
      if (subject === FRAME) {
        expect(part('hilos-channel-frame-source')?.textContent?.trim()).toBe(
          subject.fallback,
        )
      }
      expect(opener().disabled).toBe(true)
      expect(part(subject.notice)).toBeNull()
      expect(button(confirm).getAttribute('aria-busy')).toBe('true')
      expect(cancel().disabled).toBe(true)
      await view.run(() => cancel().click())
      expect(part(confirm)).not.toBeNull()

      await view.answer(success)
      if (success) {
        expect(part(confirm)).toBeNull()
      } else {
        expect(part(now)?.textContent?.trim()).toBe(subject.fallback)
        expect(part(subject.notice)?.parentElement).toBe(slot)
        expect(part(subject.notice)?.textContent).toContain(
          HILOS_COMMUNICATIONS_RESET_COPY.alreadyReset,
        )
        expect(part(error)?.textContent).toContain(subject.refusal)
        expect(button(confirm).disabled).toBe(true)
        expect(cancel().disabled).toBe(false)
      }
    },
  )

  it.each([true, false])(
    'closes on navigation and keeps a late reply out of the reopened window (success: %s)',
    async (success) => {
      const view = await mount()
      await view.run(() => opener().click())
      await view.run(() => button(confirm).click())
      expect(view.sent).toHaveLength(1)
      await view.run(view.leave)
      expect(part(confirm)).toBeNull()
      if (view.focus) expect(view.focus.at(-1)).toBe('')

      await view.run(view.revisit)
      await view.run(() => opener().click())
      expect(button(confirm).disabled).toBe(false)
      await view.run(() => button(confirm).click())
      expect(view.sent).toHaveLength(2)
      expect(view.sent[1].requestId).not.toBe(view.sent[0].requestId)

      const toast = vi.spyOn(hilosToasts, 'push')
      try {
        await view.answer(success, 0)
        expect(button(confirm).getAttribute('aria-busy')).toBe('true')
        expect(part(error)).toBeNull()
        if (!success) {
          expect(toast).toHaveBeenCalledWith(subject.refusal, {
            severity: 'error',
          })
        }
      } finally {
        toast.mockRestore()
      }

      await view.answer(true, 1)
      expect(part(confirm)).toBeNull()
    },
  )
}

export function registerCommunicationsFieldResetCases(
  runner: Runner,
  mount: () => Promise<FieldResetView>,
): void {
  const { expect, it } = runner
  registerCases(runner, FIELD, mount)
  const confirm = 'hilos-channel-reset-confirm'
  const reset = () => fieldButton(FIELD.opener)

  it('keeps Reset disabled after an override returns until the window reopens', async () => {
    const view = await mount()
    await view.run(() => reset().click())
    await view.run(view.resetElsewhere)
    expect(button(confirm).disabled).toBe(true)
    await view.run(view.restoreOverride)
    expect(reset().disabled).toBe(false)
    expect(part('hilos-channel-reset-now')?.textContent?.trim()).toBe(
      FIELD.initial,
    )
    expect(part(FIELD.notice)?.textContent).toContain(
      HILOS_COMMUNICATIONS_RESET_COPY.alreadyReset,
    )
    expect(button(confirm).disabled).toBe(true)
    await view.run(() => button(confirm).click())
    expect(view.sent).toEqual([])

    await view.run(() => cancel().click())
    await view.run(() => reset().click())
    expect(button(confirm).disabled).toBe(false)
    expect(part(FIELD.notice)).toBeNull()
  })

  it('hands off the table focus between idle windows and keeps it during a reset', async () => {
    const view = await mount()
    const edit = () => fieldButton('hilos-channel-field-edit-from')
    const editInput = 'hilos-channel-edit-value'
    const save = 'hilos-channel-edit-save'
    const { focus } = view
    expect(focus).toEqual([])

    await view.run(() => edit().click())
    expect(part(editInput)).not.toBeNull()
    const rowKey = focus.at(-1)
    await view.run(() => reset().click())
    expect(part(editInput)).toBeNull()
    expect(focus).toEqual([rowKey, '', rowKey])
    await view.run(() => edit().click())
    expect(part(confirm)).toBeNull()
    expect(part(editInput)).not.toBeNull()
    expect(focus).toEqual([rowKey, '', rowKey, '', rowKey])

    await view.run(() => reset().click())
    await view.run(() => button(confirm).click())
    await view.run(() => edit().click())
    expect(part(editInput)).toBeNull()
    expect(button(confirm).getAttribute('aria-busy')).toBe('true')
    expect(focus).toEqual([rowKey, '', rowKey, '', rowKey, '', rowKey])
    await view.answer(true)
    expect(focus.at(-1)).toBe('')

    await view.run(() => edit().click())
    await view.typeDraft('+2000')
    const input = part(editInput)
    expect(input).not.toBeNull()
    await view.run(() => button(save).click())
    expect(view.sent).toHaveLength(2)
    expect(view.sent[1]).toMatchObject({
      action: 'communications_channel_set',
      payload: { channel: 'sms', field: 'from', value: '+2000' },
    })
    expect(button(save).getAttribute('aria-busy')).toBe('true')

    const focusWhileSaving = [...focus]
    const resetWhileSaving = reset()
    expect(resetWhileSaving.disabled).toBe(false)
    await view.run(() => resetWhileSaving.click())
    expect(part(confirm)).toBeNull()
    expect(part(editInput)).toBe(input)
    expect(button(save).getAttribute('aria-busy')).toBe('true')
    expect(focus.slice(-2)).toEqual(['', rowKey])
    expect(focus).toEqual(focusWhileSaving)
    expect(view.sent).toHaveLength(2)
    await view.answer(true)
  })

  it('releases the old context focus while its reset is pending', async () => {
    const view = await mount()
    await view.run(() => reset().click())
    await view.run(() => button(confirm).click())
    await view.replaceContext()
    expect(view.focus.at(-1)).toBe('')
    expect(part(confirm)).toBeNull()

    await view.run(() => reset().click())
    await view.answer(false, 0)
    expect(button(confirm).disabled).toBe(false)
    expect(part('hilos-action-error')).toBeNull()
  })
}

export function registerCommunicationsFrameResetCases(
  runner: Runner,
  mount: () => Promise<ResetView>,
): void {
  registerCases(runner, FRAME, mount)
}
