import { hilosToasts } from '@hilos/core/base'
import type * as Vitest from 'vitest'

type Outcome = 'success' | 'fail'
type Runner = Pick<typeof Vitest, 'expect' | 'it' | 'vi'>

interface OauthResetView {
  readonly root: HTMLElement
  readonly focus: readonly string[]
  readonly sent: readonly { requestId?: string }[]
  pushUpdate(value: string, source?: string): void
  answer(outcome: Outcome, requestId?: string): void
  leave(): void
  revisit(): void
  replaceContext(value: string): Promise<readonly string[]>
  typeDraft(value: string): void | Promise<void>
  run(operation: () => void): Promise<void>
}

interface ProviderResetView extends OauthResetView {
  setConfigured(configured: boolean): void
}

interface ResetSubject {
  readonly name: 'field' | 'redirect'
  readonly key: string
  readonly editId: string
  readonly resetId: string
  readonly initial: string
  readonly fallback: string
  readonly refusal: string
}

const REDIRECT = {
  name: 'redirect',
  key: 'oauth_redirect_uri',
  editId: 'hilos-oauth-redirect-edit',
  resetId: 'hilos-oauth-redirect-reset',
  initial: 'https://a.example/cb',
  fallback: 'https://env.example/cb',
  refusal: 'The address refused the reset.',
} satisfies ResetSubject

const FIELD = {
  name: 'field',
  key: 'oauth:github/client_id',
  editId: 'hilos-oauth-field-edit-client_id',
  resetId: 'hilos-oauth-field-reset-client_id',
  initial: 'Iv1.a',
  fallback: 'Iv1.env',
  refusal: 'The provider refused the reset.',
} satisfies ResetSubject

function part(root: HTMLElement, id: string): HTMLElement | null {
  return root.querySelector(`[data-id="${id}"]`)
}

function button(root: HTMLElement, id: string): HTMLButtonElement {
  return root.querySelector<HTMLButtonElement>(`[data-id="${id}"]`)!
}

function cancel(root: HTMLElement): HTMLButtonElement {
  return Array.from(
    root.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
  ).find((element) => element.textContent?.trim() === 'Cancel')!
}

function registerCases(
  { expect, it, vi }: Runner,
  subject: ResetSubject,
  mount: (initial: string) => Promise<OauthResetView>,
): void {
  const prefix = `hilos-oauth-${subject.name}-reset`
  const confirmId = `${prefix}-confirm`
  const noticeId = `${prefix}-gone`
  const inputId = `hilos-oauth-${subject.name}-input`

  it('reserves the notice and keeps Reset locked until the window reopens', async () => {
    const { root, run, pushUpdate, sent } = await mount(subject.initial)
    await run(() => button(root, subject.resetId).click())
    const slot = part(root, `${noticeId}-slot`)
    expect(slot?.getAttribute('role')).toBe('status')
    expect(slot?.getAttribute('aria-live')).toBe('polite')
    expect(part(root, noticeId)).toBeNull()

    await run(() => pushUpdate(subject.fallback, 'env'))
    expect(part(root, noticeId)?.parentElement).toBe(slot)
    expect(slot?.textContent).toContain('Already reset elsewhere.')
    expect(button(root, confirmId).disabled).toBe(true)

    await run(() => pushUpdate(subject.initial))
    expect(part(root, `${prefix}-now`)?.textContent?.trim()).toBe(
      subject.initial,
    )
    expect(part(root, noticeId)?.parentElement).toBe(slot)
    expect(button(root, confirmId).disabled).toBe(true)
    await run(() => button(root, confirmId).click())
    expect(sent).toEqual([])

    await run(() => cancel(root).click())
    await run(() => button(root, subject.resetId).click())
    expect(part(root, noticeId)).toBeNull()
    expect(button(root, confirmId).disabled).toBe(false)
  })

  it('hands off focus from edit, then holds the confirmed value through its own echo', async () => {
    const { root, run, pushUpdate, answer, focus, sent } = await mount(
      subject.initial,
    )

    await run(() => button(root, subject.editId).click())
    expect(part(root, inputId)).not.toBeNull()
    await run(() => button(root, subject.resetId).click())
    expect(part(root, inputId)).toBeNull()
    expect(focus).toEqual([subject.key, '', subject.key])

    await run(() => button(root, confirmId).click())
    expect(sent).toHaveLength(1)
    await run(() => pushUpdate(subject.fallback, 'env'))
    expect(part(root, `${prefix}-now`)?.textContent?.trim()).toBe(
      subject.initial,
    )
    expect(part(root, noticeId)).toBeNull()
    expect(button(root, confirmId).getAttribute('aria-busy')).toBe('true')
    expect(cancel(root).disabled).toBe(true)
    expect(focus).toEqual([subject.key, '', subject.key])

    await run(() => button(root, subject.editId).click())
    expect(part(root, inputId)).toBeNull()
    expect(part(root, confirmId)).not.toBeNull()
    expect(focus).toEqual([subject.key, '', subject.key])

    await run(() => answer('fail'))
    expect(part(root, `${prefix}-now`)?.textContent?.trim()).toBe(
      subject.fallback,
    )
    expect(part(root, noticeId)?.textContent).toContain(
      'Already reset elsewhere.',
    )
    expect(part(root, 'hilos-action-error')?.textContent).toContain(
      subject.refusal,
    )
    expect(cancel(root).disabled).toBe(false)
  })

  it('lets edit take the idle reset focus and keeps it while saving', async () => {
    const { root, run, typeDraft, focus, answer } = await mount(subject.initial)
    await run(() => button(root, subject.resetId).click())
    await run(() => button(root, subject.editId).click())
    expect(part(root, confirmId)).toBeNull()
    expect(part(root, inputId)).not.toBeNull()
    expect(focus).toEqual([subject.key, '', subject.key])

    await typeDraft(subject.fallback)
    await run(() => button(root, `hilos-oauth-${subject.name}-save`).click())
    await run(() => button(root, subject.resetId).click())
    expect(part(root, confirmId)).toBeNull()
    expect(part(root, inputId)).not.toBeNull()
    expect(focus).toEqual([subject.key, '', subject.key])

    await run(() => answer('success'))
    expect(part(root, 'modal')).toBeNull()
    expect(focus).toEqual([subject.key, '', subject.key, ''])
  })

  it('disposes the in-flight window and releases the old focus on context change', async () => {
    const { root, run, focus, answer, replaceContext } = await mount(
      subject.initial,
    )
    await run(() => button(root, subject.resetId).click())
    await run(() => button(root, confirmId).click())

    const nextFocus = await replaceContext(subject.fallback)
    expect(part(root, 'modal')).toBeNull()
    expect(focus).toEqual([subject.key, ''])
    expect(nextFocus).toEqual([])

    await run(() => button(root, subject.resetId).click())
    expect(part(root, `${prefix}-now`)?.textContent?.trim()).toBe(
      subject.fallback,
    )
    await run(() => answer('fail'))
    expect(part(root, 'hilos-action-error')).toBeNull()
    expect(button(root, confirmId).disabled).toBe(false)
    expect(nextFocus).toEqual([subject.key])
  })

  it.each(['success', 'fail'] as const)(
    'keeps a reopened reset independent of a late %s',
    async (outcome) => {
      const { root, run, sent, focus, leave, revisit, answer } = await mount(
        subject.initial,
      )
      await run(() => button(root, subject.resetId).click())
      await run(() => button(root, confirmId).click())
      const firstRequest = sent[0].requestId!

      await run(leave)
      expect(part(root, 'modal')).toBeNull()
      expect(focus).toEqual([subject.key, ''])

      await run(revisit)
      await run(() => button(root, subject.resetId).click())
      expect(button(root, confirmId).disabled).toBe(false)
      await run(() => button(root, confirmId).click())
      expect(sent).toHaveLength(2)
      expect(sent[1].requestId).not.toBe(firstRequest)

      const toast = vi.spyOn(hilosToasts, 'push')
      try {
        await run(() => answer(outcome, firstRequest))
        expect(button(root, confirmId).getAttribute('aria-busy')).toBe('true')
        expect(part(root, 'hilos-action-error')).toBeNull()
        expect(focus).toEqual([subject.key, '', subject.key])
        if (outcome === 'fail') {
          expect(toast).toHaveBeenCalledWith(subject.refusal, {
            severity: 'error',
          })
        }
      } finally {
        toast.mockRestore()
      }

      await run(() => answer('success'))
      expect(part(root, 'modal')).toBeNull()
      expect(focus).toEqual([subject.key, '', subject.key, ''])
    },
  )
}

/**
 * Run return-address confirmation scenarios against a real SDK page.
 *
 * @param runner The local Vitest instance.
 * @param mount The local backend fixture and view lifecycle.
 */
export function registerOauthRedirectResetCases(
  runner: Runner,
  mount: (initial: string) => Promise<OauthResetView>,
): void {
  registerCases(runner, REDIRECT, mount)
}

/**
 * Run provider-field confirmation scenarios against a real SDK page.
 *
 * @param runner The local Vitest instance.
 * @param mount The local backend fixture and view lifecycle.
 */
export function registerOauthProviderResetCases(
  runner: Runner,
  mount: (initial: string) => Promise<ProviderResetView>,
): void {
  registerCases(runner, FIELD, mount)
  const { expect, it } = runner
  it('holds the sign-in warning while saving and reads the provider again after refusal', async () => {
    const { root, run, answer, revisit, setConfigured } = await mount(
      FIELD.initial,
    )
    const warning = 'hilos-oauth-field-reset-signin'
    await run(() => button(root, FIELD.resetId).click())
    expect(part(root, warning)?.textContent).toContain('stops being offered.')

    await run(() => button(root, 'hilos-oauth-field-reset-confirm').click())
    await run(revisit)
    await run(() => setConfigured(false))
    expect(part(root, warning)?.textContent).toContain('stops being offered.')

    await run(() => answer('fail'))
    expect(part(root, warning)).toBeNull()
    expect(button(root, 'hilos-oauth-field-reset-confirm').disabled).toBe(false)
    await run(() => setConfigured(true))
    expect(part(root, warning)?.textContent).toContain('stops being offered.')
  })
}
