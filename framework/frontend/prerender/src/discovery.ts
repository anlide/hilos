// Resolve the framework's prerender pages to their routes and project-supplied
// content components. A missing route or component fails the build because
// every declared prerender page needs a static output (HIL-211 Flow Q3).

import { HILOS_PAGE_ROUTES, HILOS_PRERENDER_PAGES } from '@hilos/core/base'

import type { ResolvedPublicPage } from './types.js'

/**
 * Resolve every prerender page to its route and content component.
 *
 * @param components Page key → content component supplied by the project.
 * @returns The resolved public pages, in `HILOS_PRERENDER_PAGES` order.
 * @throws Error if a page has no route in `HILOS_PAGE_ROUTES` or no content
 *   component in `components`.
 */
export function discoverPublicRoutes<TComponent>(
  components: Record<string, TComponent>,
): ResolvedPublicPage<TComponent>[] {
  return HILOS_PRERENDER_PAGES.map((page) => {
    const route = HILOS_PAGE_ROUTES[page]
    if (route === undefined) {
      throw new Error(
        `Public page "${page}" has no route in HILOS_PAGE_ROUTES.`,
      )
    }

    const component = components[page]
    if (component === undefined) {
      throw new Error(
        `Public page "${page}" (${route}) has no content component.`,
      )
    }

    return { page, route, component }
  })
}
