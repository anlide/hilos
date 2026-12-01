// Shared behavior of the merge strip, exercised through each SDK's own view.
import { getByRole } from '@testing-library/dom'
import type * as Vitest from 'vitest'

type MergeSectionTestRunner = Pick<typeof Vitest, 'describe' | 'expect' | 'it'>

/** The real merge strip and its framework-specific lifecycle. */
export interface UserMergeSectionView {
  readonly root: ParentNode
  readonly viewRequests: () => number
  update(status: string | null): Promise<void>
  click(button: HTMLButtonElement): Promise<void>
  unmount(): Promise<void>
}

type MountUserMergeSection = (
  status: string | null,
) => Promise<UserMergeSectionView>

/** Read the strip's words outside its inaccessible twin. */
function stripWords(strip: Element): string {
  const copy = strip.cloneNode(true) as Element
  copy.querySelectorAll('[aria-hidden="true"]').forEach((node) => node.remove())
  return (copy.textContent ?? '').replace(/\s+/g, ' ').trim()
}

/** Register the idle, live and cleared states of the merge strip. */
export function registerUserMergeSectionCases(
  sdk: string,
  runner: MergeSectionTestRunner,
  mount: MountUserMergeSection,
): void {
  const { describe, expect, it } = runner

  describe(`HilosUserMergeSection on ${sdk}`, () => {
    it('reserves an inaccessible space, then shows and clears one stage and its action', async () => {
      const view = await mount(null)
      try {
        const strip = view.root.querySelector<HTMLElement>(
          '[data-id="hilos-user-merge"]',
        )!
        const status = () =>
          strip.querySelector('[data-id="hilos-user-merge-status"]')
        const idle = strip.querySelector('[aria-hidden="true"]')!
        const focusable =
          'button, a[href], input, select, textarea, [tabindex], [contenteditable]'
        expect(idle.getAttribute('aria-hidden')).toBe('true')
        expect(idle.hasAttribute('inert')).toBe(true)
        expect(idle.matches(focusable)).toBe(false)
        expect(idle.querySelector(focusable)).toBeNull()
        expect(strip.querySelector(focusable)).toBeNull()
        expect(status()).toBeNull()
        expect(stripWords(strip)).toBe('')

        await view.update('Merge in progress')

        expect(
          strip.querySelectorAll('[data-id="hilos-user-merge-status"]'),
        ).toHaveLength(1)
        expect(status()?.textContent?.trim()).toBe('Merge in progress')
        expect(stripWords(strip)).toMatch(/^Merge in progress\s*View merge$/)
        expect(strip.querySelectorAll(focusable)).toHaveLength(1)
        const button = strip.querySelector<HTMLButtonElement>(
          'button[data-id="hilos-user-merge-view"]',
        )!
        expect(getByRole(strip, 'button', { name: 'View merge' })).toBe(button)
        expect(button.tabIndex).toBe(0)
        expect(button.disabled).toBe(false)
        expect(button.closest('[aria-hidden="true"], [inert]')).toBeNull()
        expect(strip.closest('[role], [aria-live]')).toBeNull()
        expect(strip.querySelector('[role], [aria-live]')).toBeNull()
        expect(view.viewRequests()).toBe(0)
        await view.click(button)
        expect(view.viewRequests()).toBe(1)

        await view.update(null)

        expect(strip.querySelector(focusable)).toBeNull()
        expect(status()).toBeNull()
        expect(stripWords(strip)).toBe('')
        expect(view.viewRequests()).toBe(1)
      } finally {
        await view.unmount()
      }
    })
  })
}
