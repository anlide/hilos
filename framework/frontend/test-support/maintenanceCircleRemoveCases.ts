import { ActionError, hilosToasts, type ActionResult } from '@hilos/core/base'
import type { expect, it } from 'vitest'

import { turnThePage } from './pageTurnFixtures.js'

/** The real Circle page, driven by its table updates and action replies. */
interface CircleRemoveView {
  readonly root: HTMLElement
  readonly dispatched: readonly {
    settle(result: ActionResult): void
    refuse(error: ActionError): void
  }[]
  change(change: () => void): Promise<void>
  updateIdentifier(identifier: string): void
  unmount(): Promise<void>
}

interface CircleRemoveRunner {
  readonly it: typeof it
  readonly expect: typeof expect
}

/**
 * Check conflict, reopening, and late replies against each SDK's rendered page.
 *
 * @param runner The instance of Vitest that owns the component test.
 * @param mount Mount the Circle page with one member at the supplied address.
 */
export function registerMaintenanceCircleRemoveCases(
  runner: CircleRemoveRunner,
  mount: (identifier: string) => Promise<CircleRemoveView>,
): void {
  const { it, expect } = runner
  const identifier = 'ann@example.test'
  const refusal = 'This verifier is no longer in the circle'
  const prefix = 'hilos-maintenance-circle-remove-'
  const button = (view: CircleRemoveView, suffix: string) =>
    view.root.querySelector<HTMLButtonElement>(`[data-id="${prefix}${suffix}"]`)
  const notice = (view: CircleRemoveView) =>
    view.root.querySelector(`[data-id="${prefix}notice"]`)
  const error = (view: CircleRemoveView) =>
    view.root.querySelector('[data-id="hilos-action-error"]')?.textContent ?? ''
  const conflict = 'This verifier changed. Close this window and confirm again.'

  it('keeps the original address and locks Remove until the dialog is reopened', async () => {
    const view = await mount(identifier)
    const address = () => view.root.querySelector('[data-id="modal"] code')
    try {
      await view.change(() => button(view, identifier)!.click())
      await view.change(() => view.updateIdentifier('ann.new@example.test'))

      expect(address()?.textContent).toBe(identifier)
      expect(notice(view)?.textContent).toContain(conflict)
      expect(button(view, 'confirm')?.textContent?.trim()).toBe('Remove')
      expect(button(view, 'confirm')?.disabled).toBe(true)
      expect(button(view, 'cancel')?.disabled).toBe(false)

      await view.change(() => view.updateIdentifier(identifier))
      expect(notice(view)?.textContent).toContain(conflict)
      expect(button(view, 'confirm')?.disabled).toBe(true)
      await view.change(() => button(view, 'confirm')!.click())
      expect(view.dispatched).toHaveLength(0)
      await view.change(() => button(view, 'cancel')!.click())
      await view.change(() => button(view, identifier)!.click())
      expect(button(view, 'confirm')?.disabled).toBe(false)
      expect(notice(view)).toBeNull()
    } finally {
      await view.unmount()
    }
  })

  it('watches the row again after the current attempt is refused', async () => {
    const view = await mount(identifier)
    try {
      await view.change(() => button(view, identifier)!.click())
      await view.change(() => button(view, 'confirm')!.click())
      await view.change(() => view.updateIdentifier('ann.new@example.test'))
      expect(notice(view)).toBeNull()

      await view.change(() => {
        view.dispatched[0]!.refuse(
          new ActionError('maintenance_circle_remove', 'fail', refusal),
        )
      })

      expect(error(view)).toContain(refusal)
      expect(notice(view)?.textContent).toContain(conflict)
      expect(button(view, 'confirm')?.disabled).toBe(true)
      expect(button(view, 'cancel')?.disabled).toBe(false)
    } finally {
      await view.unmount()
    }
  })

  it.each(['success', 'refusal'] as const)(
    'closes on a page turn and keeps the next opening through a late %s',
    async (outcome) => {
      const view = await mount(identifier)
      try {
        await view.change(() => button(view, identifier)!.click())
        await view.change(() => button(view, 'confirm')!.click())
        expect(view.dispatched).toHaveLength(1)
        expect(button(view, 'cancel')?.disabled).toBe(true)

        await view.change(() => turnThePage())
        expect(button(view, 'confirm')).toBeNull()
        await view.change(() => button(view, identifier)!.click())
        expect(button(view, 'confirm')?.disabled).toBe(false)

        await view.change(() => {
          if (outcome === 'success') view.dispatched[0]!.settle({})
          else {
            view.dispatched[0]!.refuse(
              new ActionError('maintenance_circle_remove', 'fail', refusal),
            )
          }
        })

        expect(button(view, 'confirm')?.disabled).toBe(false)
        expect(error(view)).not.toContain(refusal)
        if (outcome === 'refusal') {
          expect(hilosToasts.toasts.get()).toMatchObject([
            { severity: 'error', message: refusal },
          ])
        }
        await view.change(() => button(view, 'confirm')!.click())
        expect(view.dispatched).toHaveLength(2)
        await view.change(() => view.dispatched[1]!.settle({}))
        expect(button(view, 'confirm')).toBeNull()
      } finally {
        await view.unmount()
      }
    },
  )
}
