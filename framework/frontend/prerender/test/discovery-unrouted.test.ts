// A prerender key missing from HILOS_PAGE_ROUTES is a build error. The mock
// supplies a key without a route to exercise that case.
import { expect, it, vi } from 'vitest'

vi.mock('@hilos/core/base', () => ({
  HILOS_PRERENDER_PAGES: ['ghost'],
  HILOS_PAGE_ROUTES: {},
}))

const { discoverPublicRoutes } = await import('../src/discovery.js')

it('throws when a prerender page has no route', () => {
  expect(() => discoverPublicRoutes({ ghost: 'component:ghost' })).toThrow(
    /no route in HILOS_PAGE_ROUTES/,
  )
})
