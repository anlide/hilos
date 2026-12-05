// The page keys mounted by this tab's outlet. The tab owns this snapshot of
// its own frontend, so it lives in a local signal outside server Hilos::$rt
// (docs/agents/framework-first.md).

import { createSignal, type ReadonlySignal } from '../state/signal.js'
import { type HilosPathResolver } from './hilosAdmin.js'

const routedPagesSignal = createSignal<ReadonlySet<string>>(new Set())

/** The mounted page keys, empty before the outlet supplies its views. */
export const hilosRoutedPages: ReadonlySignal<ReadonlySet<string>> =
  routedPagesSignal

const KEPT_IN_INTEGRATIONS = 'kept in Integrations'

/** The shared pointer from a service's own section to its secret keys. */
export const HILOS_INTEGRATIONS_SECRET_POINTER_COPY = {
  field: `· ${KEPT_IN_INTEGRATIONS}`,
  count: (count: number) => `${count} secret, ${KEPT_IN_INTEGRATIONS}`,
} as const

/**
 * Resolve a link to a page that the tab can actually draw.
 *
 * @param resolvePath The app router's path resolver.
 * @param mountedPages The keys from the outlet's view map.
 * @param page The target page key.
 * @param params The target's route parameters, if any.
 */
export function resolveMountedHilosPath(
  resolvePath: HilosPathResolver,
  mountedPages: ReadonlySet<string>,
  page: string,
  params?: Record<string, string>,
): string | undefined {
  return mountedPages.has(page) ? resolvePath(page, params) : undefined
}

/**
 * Publish the page keys from the outlet's current view map.
 *
 * @param keys The outlet's new snapshot of mounted page keys.
 */
export function publishRoutedPages(keys: ReadonlySet<string>): void {
  routedPagesSignal.set(keys)
}

/**
 * Clear the page keys when the disposing outlet still owns the publication.
 *
 * @param keys The snapshot last published by that outlet.
 */
export function clearRoutedPages(keys: ReadonlySet<string>): void {
  if (routedPagesSignal.get() === keys) {
    routedPagesSignal.set(new Set())
  }
}
