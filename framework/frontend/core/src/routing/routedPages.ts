// The page keys mounted by this tab's outlet. The tab owns this snapshot of
// its own frontend, so it lives in a local signal outside server Hilos::$rt
// (docs/agents/framework-first.md).

import { createSignal, type ReadonlySignal } from '../state/signal.js'

const routedPagesSignal = createSignal<ReadonlySet<string>>(new Set())

/** The mounted page keys, empty before the outlet supplies its views. */
export const hilosRoutedPages: ReadonlySignal<ReadonlySet<string>> =
  routedPagesSignal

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
