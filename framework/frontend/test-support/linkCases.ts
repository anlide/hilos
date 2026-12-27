// Direct href/current behavior shared by each SDK's real HilosLink.
import {
  createSignal,
  HilosPages,
  resolveHilosPath,
  type HilosRouter,
} from '@hilos/core/base'
import type * as Vitest from 'vitest'

type LinkRunner = Pick<typeof Vitest, 'describe' | 'it' | 'expect'>

/** The caller's optional decision, before translating it to native attrs. */
export interface LinkInput {
  to: string
  current: 'page' | null | undefined
  search?: string
}

/** One real anchor and its native update/destruction boundaries. */
export interface LinkView {
  readonly root: HTMLElement
  readonly navigations: readonly (readonly unknown[])[]
  update(input: LinkInput): Promise<void>
  unmount(): Promise<void>
}

/** Test router double and its recorded `navigate` argument tuples. */
export interface LinkRouter {
  readonly router: HilosRouter
  readonly navigations: readonly (readonly unknown[])[]
}

type MountLink = (input: LinkInput) => Promise<LinkView>

/** Stand at Billing so the component itself decides whether paths match. */
export function createLinkRouter(): LinkRouter {
  const navigations: (readonly unknown[])[] = []
  const router = {
    currentPath: createSignal(resolveHilosPath(HilosPages.BILLING)),
    navigate: (...args: unknown[]) => {
      navigations.push(args)
    },
  } as unknown as HilosRouter

  return { router, navigations }
}

/**
 * Dispatch a click on the anchor and return whether the link handler prevented
 * the default browser navigation before the event reached `document.body`.
 */
function clickAnchor(
  anchor: HTMLAnchorElement,
  init: MouseEventInit = {},
): boolean {
  let intercepted = false
  const stopDefaultNavigation = (event: MouseEvent): void => {
    intercepted = event.defaultPrevented
    event.preventDefault()
  }
  document.body.addEventListener('click', stopDefaultNavigation)
  try {
    anchor.dispatchEvent(
      new MouseEvent('click', {
        bubbles: true,
        cancelable: true,
        button: 0,
        ...init,
      }),
    )
  } finally {
    document.body.removeEventListener('click', stopDefaultNavigation)
  }
  return intercepted
}

/** Register all six original caller-override and path-match combinations. */
export function registerLinkCases(
  sdk: string,
  runner: LinkRunner,
  mount: MountLink,
): void {
  const { describe, it, expect } = runner
  const billing = resolveHilosPath(HilosPages.BILLING)
  const dashboard = resolveHilosPath(HilosPages.DASHBOARD)
  const settings = resolveHilosPath(HilosPages.SETTINGS)
  describe(`HilosLink on ${sdk}`, () => {
    it.each([
      ['default, matching path', undefined, billing, '/hilos/billing', 'page'],
      ['default, different path', undefined, dashboard, '/hilos', null],
      ['cleared, matching path', null, billing, '/hilos/billing', null],
      ['cleared, different path', null, dashboard, '/hilos', null],
      ['page, matching path', 'page', billing, '/hilos/billing', 'page'],
      ['page, different path', 'page', dashboard, '/hilos', 'page'],
    ] as const)('%s', async (_name, current, to, href, expected) => {
      const view = await mount({ to: billing, current: 'page' })
      try {
        await view.update({ to, current })
        const anchor = view.root.querySelector('a')
        expect(anchor).not.toBeNull()
        expect(anchor?.getAttribute('href')).toBe(href)
        expect(anchor?.textContent?.trim()).toBe('Billing')
        expect(anchor?.getAttribute('aria-current')).toBe(expected)
      } finally {
        await view.unmount()
      }
    })

    it('passes search state on plain primary click without changing href or leaking search to the DOM', async () => {
      const view = await mount({
        to: settings,
        current: undefined,
        search: 'moderation.',
      })
      try {
        const anchor = view.root.querySelector('a')
        expect(anchor).not.toBeNull()
        expect(anchor?.getAttribute('href')).toBe('/hilos/settings')
        expect(anchor?.hasAttribute('search')).toBe(false)

        expect(clickAnchor(anchor!)).toBe(true)
        expect(view.navigations).toStrictEqual([
          ['/hilos/settings', { search: 'moderation.' }],
        ])
      } finally {
        await view.unmount()
      }
    })

    it('calls navigate with a single argument when search is omitted or cleared', async () => {
      const view = await mount({ to: settings, current: undefined })
      try {
        const anchor = view.root.querySelector('a')
        expect(anchor).not.toBeNull()
        expect(anchor?.getAttribute('href')).toBe('/hilos/settings')
        expect(anchor?.hasAttribute('search')).toBe(false)

        expect(clickAnchor(anchor!)).toBe(true)
        expect(view.navigations).toStrictEqual([['/hilos/settings']])

        await view.update({
          to: settings,
          current: undefined,
          search: 'moderation.',
        })
        await view.update({ to: settings, current: undefined })
        expect(anchor?.getAttribute('href')).toBe('/hilos/settings')
        expect(anchor?.hasAttribute('search')).toBe(false)

        expect(clickAnchor(anchor!)).toBe(true)
        expect(view.navigations).toStrictEqual([
          ['/hilos/settings'],
          ['/hilos/settings'],
        ])
      } finally {
        await view.unmount()
      }
    })

    it.each([
      ['ctrlKey', { ctrlKey: true }],
      ['metaKey', { metaKey: true }],
      ['shiftKey', { shiftKey: true }],
      ['altKey', { altKey: true }],
      ['non-primary button', { button: 1 }],
    ] as const)(
      'leaves %s clicks to the browser without calling navigate',
      async (_name, init) => {
        const view = await mount({
          to: settings,
          current: undefined,
          search: 'moderation.',
        })
        try {
          const anchor = view.root.querySelector('a')
          expect(anchor).not.toBeNull()
          expect(anchor?.getAttribute('href')).toBe('/hilos/settings')
          expect(anchor?.hasAttribute('search')).toBe(false)

          expect(clickAnchor(anchor!, init)).toBe(false)
          expect(view.navigations).toEqual([])
        } finally {
          await view.unmount()
        }
      },
    )
  })
}
