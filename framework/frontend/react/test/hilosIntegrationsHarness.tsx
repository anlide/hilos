import { act, cleanup, render } from '@testing-library/react'
import { StrictMode, type ReactNode } from 'react'
import { afterEach, vi } from 'vitest'
import { INTEGRATIONS_OVERVIEW_DATA } from '@hilos/core/admin/integrations'
import {
  createSignal,
  HilosPages,
  pageIdentity,
  resolveHilosPath,
  ScopeManager,
  type HilosPageKey,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'

import { HilosRouterContext } from '../src/hilosRouterContext.js'

afterEach(cleanup)

/** Mount the Integrations overview and publish its page snapshot and updates. */
export function integrationsHarness() {
  const page = HilosPages.INTEGRATIONS
  const scopes = new ScopeManager()
  const scope = scopes.openPage(page)
  const identity = {
    pageLabel: 'Integrations',
    pageHeadOwner: {
      page,
      label: 'Integrations',
      lead: '',
      icon: null,
    },
    pageTabs: [
      { page, label: 'Overview' },
      { page: HilosPages.INTEGRATIONS_SECRETS, label: 'Service keys' },
    ],
  }
  for (const [key, value] of Object.entries(identity))
    scope.data.set(key, value)

  const router: HilosRouter = {
    currentRoute: createSignal<PageRouteMatch>({
      page,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(resolveHilosPath(page) ?? ''),
    currentTitle: createSignal('Integrations'),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath(key: string, params?: Record<string, string>) {
      return resolveHilosPath(key as HilosPageKey, params)
    },
    navigate: vi.fn(),
    clearPageError() {},
    denyCurrentPage() {},
    awaitPageAnswer() {},
    onLeave: () => () => {},
    replacePath() {},
    start() {},
    stop() {},
  }

  return {
    context: { scopes },
    mount: (node: ReactNode) =>
      render(
        <StrictMode>
          <HilosRouterContext.Provider value={router}>
            {node}
          </HilosRouterContext.Provider>
        </StrictMode>,
      ),
    showOverview(data: unknown) {
      act(() => scope.data.set(INTEGRATIONS_OVERVIEW_DATA, data))
    },
  }
}
