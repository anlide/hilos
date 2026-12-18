// HilosView's existing error and auth groups, with real per-SDK outlets.
import {
  AUTH_SURFACE_HEADING_ID,
  createSignal,
  type AuthGate,
  type HilosRouter,
  type PageSubscriptionError,
  type WritableSignal,
} from '@hilos/core/base'
import type * as Vitest from 'vitest'

import {
  NOT_FOUND,
  NOT_SERVED_TRAIL,
  routerWithError,
  UNAUTHORIZED,
} from './errorPageFixtures.js'
import { turnThePage } from './pageTurnFixtures.js'

type PageErrorViewTestRunner = Pick<typeof Vitest, 'describe' | 'it' | 'expect'>

/** Controlled external inputs, never a replacement for the outlet's decisions. */
export interface PageErrorViewInput {
  router: HilosRouter
  authSurface?: { heading?: string }
  authGate?: AuthGate
}

/** The real outlet, including its auth modal wherever the SDK mounts it. */
export interface PageErrorView {
  readonly root: ParentNode
  flush(change?: () => void): Promise<void>
}

/** Keep creation and every step inside the framework's cleanup lifetime. */
export type WithPageErrorView = (
  input: PageErrorViewInput,
  steps: (view: PageErrorView) => Promise<void>,
) => Promise<void>

/** A gate's controlled signal is input to the real outlet and modal. */
function gate(open = false): AuthGate {
  return {
    modalOpen: createSignal(open),
    requireAuth: () => {},
    dismiss: () => {},
  }
}

/** Register the complete error/auth union from the ErrorPage discovery entries. */
export function registerPageErrorViewCases(
  sdk: string,
  runner: PageErrorViewTestRunner,
  withPageErrorView: WithPageErrorView,
): void {
  const { describe, it, expect } = runner
  const errorSelector = '[data-id="page-error"]'
  const pageSelector = '[data-id="user-page"]'
  const authSelector = '[data-id="auth-surface"]'
  const modalSelector = '[data-id="modal"]'

  describe(`HilosView page error on ${sdk}`, () => {
    it('renders the error surface in place of the mapped page', async () => {
      await withPageErrorView(
        { router: routerWithError(NOT_FOUND) },
        async ({ root }) => {
          expect(root.querySelector(errorSelector)).not.toBeNull()
          expect(root.querySelector(pageSelector)).toBeNull()
        },
      )
    })

    it('renders the mapped page when there is no error', async () => {
      await withPageErrorView(
        { router: routerWithError(null) },
        async ({ root }) => {
          expect(root.querySelector(pageSelector)).not.toBeNull()
          expect(root.querySelector(errorSelector)).toBeNull()
        },
      )
    })
  })

  describe(`HilosView auth gate on ${sdk}`, () => {
    it('mounts the auth surface in place of ErrorPage on an anonymous 401', async () => {
      await withPageErrorView(
        {
          router: routerWithError(UNAUTHORIZED),
          authSurface: {},
          authGate: gate(),
        },
        async ({ root }) => {
          expect(root.querySelector(authSelector)).not.toBeNull()
          expect(root.querySelector(errorSelector)).toBeNull()
          expect(root.querySelector(pageSelector)).toBeNull()
        },
      )
    })

    it('still renders ErrorPage for a non-401 error', async () => {
      await withPageErrorView(
        {
          router: routerWithError(NOT_FOUND),
          authSurface: {},
          authGate: gate(),
        },
        async ({ root }) => {
          expect(root.querySelector(errorSelector)).not.toBeNull()
          expect(root.querySelector(authSelector)).toBeNull()
        },
      )
    })

    it('falls back to ErrorPage on a 401 without a registered surface', async () => {
      await withPageErrorView(
        { router: routerWithError(UNAUTHORIZED) },
        async ({ root }) => {
          expect(root.querySelector(errorSelector)).not.toBeNull()
          expect(root.querySelector(authSelector)).toBeNull()
        },
      )
    })

    it('shows the same auth surface in a modal when the gate opens', async () => {
      const modalOpen = createSignal(false)
      await withPageErrorView(
        {
          router: routerWithError(null),
          authSurface: {},
          authGate: { ...gate(), modalOpen },
        },
        async (view) => {
          expect(view.root.querySelector(modalSelector)).toBeNull()
          expect(view.root.querySelector(authSelector)).toBeNull()
          await view.flush(() => modalOpen.set(true))
          const modal = view.root.querySelector(modalSelector)
          expect(modal).not.toBeNull()
          expect(modal?.getAttribute('role')).toBe('dialog')
          expect(modal?.getAttribute('aria-modal')).toBe('true')
          expect(modal?.querySelector(authSelector)).not.toBeNull()
          expect(view.root.querySelectorAll(authSelector)).toHaveLength(1)
          expect(view.root.querySelector(pageSelector)).not.toBeNull()
        },
      )
    })

    it('names the modal with the heading the surface draws', async () => {
      await withPageErrorView(
        {
          router: routerWithError(null),
          authSurface: { heading: 'Confirm your email' },
          authGate: gate(true),
        },
        async ({ root }) => {
          const dialog = root.querySelector(modalSelector)
          expect(dialog).not.toBeNull()
          expect(dialog?.getAttribute('aria-labelledby')).toBe(
            AUTH_SURFACE_HEADING_ID,
          )
          const heading = root.querySelector(`#${AUTH_SURFACE_HEADING_ID}`)
          expect(heading?.textContent).toBe('Confirm your email')
          expect(dialog?.contains(heading)).toBe(true)
          expect(dialog?.getAttribute('aria-label')).toBe('Sign in')
        },
      )
    })

    it('closes the modal through the gate when the tab leaves the page', async () => {
      const modalOpen = createSignal(true)
      let dismissed = 0
      await withPageErrorView(
        {
          router: routerWithError(null),
          authSurface: {},
          authGate: {
            ...gate(),
            modalOpen,
            dismiss: () => {
              dismissed += 1
              modalOpen.set(false)
            },
          },
        },
        async (view) => {
          expect(view.root.querySelector(modalSelector)).not.toBeNull()

          await view.flush(() => turnThePage('session'))
          expect(view.root.querySelector(modalSelector)).not.toBeNull()
          expect(dismissed).toBe(0)

          await view.flush(() => turnThePage('leave'))
          expect(dismissed).toBe(1)
          expect(view.root.querySelector(modalSelector)).toBeNull()
          expect(view.root.querySelector(authSelector)).toBeNull()
        },
      )
    })

    it('keeps the Sign in name for a surface that carries no heading', async () => {
      await withPageErrorView(
        {
          router: routerWithError(null),
          authSurface: {},
          authGate: gate(true),
        },
        async ({ root }) => {
          expect(root.querySelector(`#${AUTH_SURFACE_HEADING_ID}`)).toBeNull()
          const dialog = root.querySelector(modalSelector)
          expect(dialog).not.toBeNull()
          expect(dialog?.getAttribute('aria-label')).toBe('Sign in')
        },
      )
    })
  })

  describe(`HilosView refusal trail on ${sdk}`, () => {
    const addresses: Record<string, string> = {
      home: '/',
      section: '/section',
      missing: '/section/missing',
    }

    /** The outlet's router, refusing with the trail and resolving its keys. */
    function routerRefusing(): {
      router: HilosRouter
      pageError: WritableSignal<PageSubscriptionError | null>
    } {
      const pageError = createSignal<PageSubscriptionError | null>(
        NOT_SERVED_TRAIL,
      )
      return {
        router: {
          ...routerWithError(null),
          pageError,
          resolvePath: (page) => addresses[page],
        },
        pageError,
      }
    }

    it('draws a not_served trail above the code: ancestors as links, the place as text', async () => {
      const { router } = routerRefusing()
      await withPageErrorView({ router }, async ({ root }) => {
        const trail = root.querySelector('nav[aria-label="breadcrumb"]')
        expect(trail).not.toBeNull()
        const items = [...trail!.querySelectorAll('li')]
        expect(
          items.map((item) => item.textContent?.replace('/', '').trim()),
        ).toEqual(['Home', 'Section', 'Missing'])
        expect(
          [...trail!.querySelectorAll('a')].map((link) => [
            link.textContent?.trim(),
            link.getAttribute('href'),
          ]),
        ).toEqual([
          ['Home', '/'],
          ['Section', '/section'],
        ])
        const current = items[2]
        expect(current?.getAttribute('aria-current')).toBe('page')
        expect(current?.querySelector('a')).toBeNull()
        const heading = root.querySelector(`${errorSelector} h1`)
        expect(
          trail!.compareDocumentPosition(heading!) &
            Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy()
      })
    })

    it('drops the trail when the next refusal carries none', async () => {
      const { router, pageError } = routerRefusing()
      await withPageErrorView({ router }, async ({ root, flush }) => {
        expect(
          root.querySelector('nav[aria-label="breadcrumb"]'),
        ).not.toBeNull()

        await flush(() => pageError.set(NOT_FOUND))

        expect(root.querySelector(errorSelector)).not.toBeNull()
        expect(root.querySelector('nav[aria-label="breadcrumb"]')).toBeNull()
      })
    })
  })
}
