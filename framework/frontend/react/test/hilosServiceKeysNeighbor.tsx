import { render } from '@testing-library/react'
import type { ComponentType } from 'react'
import {
  createAppPageRouter,
  createHilosRouter,
  createSignal,
  HilosPages,
} from '@hilos/core/base'

import { HilosView } from '../src/HilosView.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'

/**
 * Open a consumer page directly with the framework route catalog and project views.
 *
 * @param path Address of the consumer page.
 * @param Neighbor View configured with the scenario's page data.
 * @param serviceKeysMounted Whether this project includes the Service keys view.
 */
export function renderServiceKeysNeighbor(
  path: string,
  Neighbor: ComponentType,
  serviceKeysMounted: boolean,
) {
  const routes = createAppPageRouter({})
  const { page } = routes.match(path)
  if (page === null) throw new Error('Expected a framework consumer page.')

  const router = createHilosRouter(
    routes,
    {
      subscribe() {},
      unsubscribe() {},
      refuseUnbuilt() {},
      pageError: createSignal(null),
      pageLoading: createSignal(false),
      pageIdentity: createSignal(undefined),
      dashboardSections: createSignal(undefined),
      clearPageError() {},
      denyCurrentPage() {},
      awaitPageAnswer() {},
    },
    {
      pathname: () => path,
      pushState() {},
      replaceState() {},
      onPopState: () => () => {},
    },
  )
  const pages = { [page]: Neighbor }
  if (serviceKeysMounted) pages[HilosPages.INTEGRATIONS_SECRETS] = () => null

  const view = render(
    <HilosRouterContext.Provider value={router}>
      <HilosView pages={pages} />
    </HilosRouterContext.Provider>,
  )
  return { ...view, router }
}
