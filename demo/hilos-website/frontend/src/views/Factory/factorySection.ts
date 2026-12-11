// The factory section: the tab row its four pages share. Each page keeps its
// own head (title and subtitle); only the row is common, with the current
// page's tab marked by the SDK frame.
import type {
  HilosPageCrumb,
  HilosStaticPageNavigation,
} from '@hilos/core/base'

import {
  PAGE_FACTORY,
  PAGE_FACTORY_CHECKS,
  PAGE_FACTORY_DARK,
  PAGE_FACTORY_PIPELINE,
} from '../../pages/keys.js'
import { router } from '../../pages/routes.js'

/** The section's tabs in display order, the opening page first. */
export const FACTORY_TABS: readonly HilosPageCrumb[] = [
  { page: PAGE_FACTORY, label: 'The factory' },
  { page: PAGE_FACTORY_PIPELINE, label: 'How a task travels' },
  { page: PAGE_FACTORY_CHECKS, label: 'Checks and acceptance' },
  { page: PAGE_FACTORY_DARK, label: 'Dark factory' },
]

/**
 * The tab row of the factory section with the given page as the current tab.
 *
 * @param page - The page key of the page being shown.
 * @returns The navigation the static page frame draws its tab row from.
 */
export function factoryNavigation(page: string): HilosStaticPageNavigation {
  return { page, tabs: FACTORY_TABS, resolvePath: router.path }
}
