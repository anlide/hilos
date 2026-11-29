// discoverPublicRoutes against the real framework catalog: every prerender key
// resolves to its route + component, and a missing component is a build error.
// The missing-route branch is covered in discovery-unrouted.test.ts.
import { HILOS_PAGE_ROUTES, HILOS_PRERENDER_PAGES } from '@hilos/core/base'
import { expect, it } from 'vitest'

import { discoverPublicRoutes } from '../src/discovery.js'

/** A component for each prerender page key. */
function allComponents(): Record<string, string> {
  return Object.fromEntries(
    HILOS_PRERENDER_PAGES.map((page) => [page, `component:${page}`]),
  )
}

it('resolves every prerender page to its route and component', () => {
  const resolved = discoverPublicRoutes(allComponents())

  expect(resolved.map(({ page }) => page)).toEqual(HILOS_PRERENDER_PAGES)
  for (const { page, route, component } of resolved) {
    expect(route).toBe(HILOS_PAGE_ROUTES[page])
    expect(component).toBe(`component:${page}`)
  }
})

it('throws when a prerender page has no content component', () => {
  const components = allComponents()
  const missing = HILOS_PRERENDER_PAGES[0]
  delete components[missing]

  expect(() => discoverPublicRoutes(components)).toThrow(/no content component/)
})
