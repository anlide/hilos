import {
  HILOS_PAGE_ROUTES,
  HILOS_SITE_MAP,
  type HilosPageKey,
  type HilosPublicPageLink,
} from './hilosPages.js'

/** A Site map link with its resolved route and page title. */
export interface HilosSiteMapLinkView {
  readonly page: HilosPageKey
  readonly label: string
  readonly title: string
  readonly href: string
}

/** A Site map row with an optional mounted companion page. */
export interface HilosSiteMapRowView {
  readonly main: HilosSiteMapLinkView
  readonly second: HilosSiteMapLinkView | null
}

/** A Site map section with at least one mounted row. */
export interface HilosSiteMapGroupView {
  readonly label: string
  readonly rows: readonly HilosSiteMapRowView[]
}

/**
 * Resolve a public framework page's tab title. Companion pages include the
 * main page label to identify their section.
 *
 * @param page The key to look up in the public page catalog.
 */
export function hilosPublicPageTitle(page: string): string | undefined {
  for (const { entries } of HILOS_SITE_MAP) {
    for (const entry of entries) {
      if (entry.page === page) return entry.label
      if (entry.second?.page === page) {
        return `${entry.label} · ${entry.second.label}`
      }
    }
  }
  return undefined
}

function linkView({ page, label }: HilosPublicPageLink): HilosSiteMapLinkView {
  return {
    page,
    label,
    title: hilosPublicPageTitle(page) ?? label,
    href: HILOS_PAGE_ROUTES[page],
  }
}

/**
 * Resolve the Site map for the current outlet. A row requires its main page,
 * and a section requires at least one row.
 *
 * @param routed The page keys mounted by the project.
 */
export function hilosSiteMapView(
  routed: ReadonlySet<string>,
): HilosSiteMapGroupView[] {
  const groups: HilosSiteMapGroupView[] = []
  for (const { label, entries } of HILOS_SITE_MAP) {
    const rows: HilosSiteMapRowView[] = []
    for (const entry of entries) {
      if (!routed.has(entry.page)) continue
      const { second } = entry
      rows.push({
        main: linkView(entry),
        second:
          second !== undefined && routed.has(second.page)
            ? linkView(second)
            : null,
      })
    }
    if (rows.length > 0) groups.push({ label, rows })
  }
  return groups
}
