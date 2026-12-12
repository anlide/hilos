// The page routes: the cold-load route registry the navigator resolves a URL
// against. The route engine and the framework admin catalog come from
// @hilos/core, so this file only declares the demo's own pages;
// `createAppPageRouter` mounts the `hilos_*` pages under them.
import {
  createAppPageRouter,
  type HilosRouteDeclaration,
} from '@hilos/core/base'

import {
  PAGE_DEMOS,
  PAGE_FACTORY,
  PAGE_FACTORY_CHECKS,
  PAGE_FACTORY_DARK,
  PAGE_FACTORY_PIPELINE,
  PAGE_HISTORY,
  PAGE_MAIN,
  PAGE_VIDEO,
} from './keys.js'

/**
 * The demo's own pages keyed to the URL path template each answers and whether
 * that page is an administrative surface. The framework pages are merged in by
 * `createAppPageRouter` rather than restated here.
 */
const APP_ROUTES: Record<string, HilosRouteDeclaration> = {
  [PAGE_MAIN]: { path: '/', admin: false },
  [PAGE_HISTORY]: { path: '/history', admin: false },
  [PAGE_FACTORY]: { path: '/factory', admin: false },
  [PAGE_FACTORY_PIPELINE]: { path: '/factory/pipeline', admin: false },
  [PAGE_FACTORY_CHECKS]: { path: '/factory/checks', admin: false },
  [PAGE_FACTORY_DARK]: { path: '/factory/dark', admin: false },
  [PAGE_DEMOS]: { path: '/demos', admin: false },
  [PAGE_VIDEO]: { path: '/video', admin: false },
}

/**
 * The page router: the application pages plus the framework catalog, resolving
 * a cold-load URL to its page key and captured route params. An address no
 * route claims resolves to no page.
 */
export const router = createAppPageRouter(APP_ROUTES)
