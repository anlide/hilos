// Turning page keys into the links the admin chrome renders: the breadcrumb
// chain, the owner's tab row and the subsection cards a page answered with, each
// entry resolved to a path in the context of the current route params, plus the
// framework's own key→path resolver. The chain and the cards themselves arrive from the backend
// catalog (routing/hilosPageIdentity); this module holds only the mapping
// to a target, so the Vue/React/Angular breadcrumb and admin-page-shell
// components stay thin. No page's content or render logic lives here — those are
// one-per-file under each project's views/ (page-module-structure rule).
//
// The mappers take the path resolver as an argument rather than reading a
// constant: a card or a crumb may name a PROJECT page, and only the
// application's merged route map knows those (HilosRouter.resolvePath).

import {
  type HilosDashboardSection,
  type HilosPageChild,
  type HilosPageCrumb,
} from './hilosPageIdentity.js'
import { createPageRouter } from './PageRouter.js'
import {
  HILOS_PAGE_ROUTES,
  HILOS_ROUTE_DECLARATIONS,
  HilosPages,
  type HilosPageKey,
} from './hilosPages.js'

/**
 * The framework's own routes as a resolver. It is the same engine cold-load
 * matching runs on, built over the same declarations, so a path produced here
 * and a path matched at startup cannot drift apart.
 */
const frameworkRoutes = createPageRouter(HILOS_ROUTE_DECLARATIONS)

/**
 * Resolve a FRAMEWORK page's cold-load path, substituting each `{param}` from
 * the given route params. An unfilled `{param?}` token is cut together with the
 * slash in front of it, so a page entered with none of its optional tail
 * resolves to the bare path.
 *
 * Its parameter admits framework page keys only, so passing a project key is a
 * compile error rather than a silent dashboard. Use it only where the key is a
 * `HilosPages` value the caller writes itself; anything that may name a project
 * page — a breadcrumb link, a navigation card — goes through
 * `HilosRouter.resolvePath`, which reads the application's merged map and says
 * so plainly when there is no address.
 *
 * @param page The Hilos page key to resolve.
 * @param params The route params to substitute, defaulting to none.
 */
export function resolveHilosPath(
  page: HilosPageKey,
  params: Record<string, string> = {},
): string {
  return (
    frameworkRoutes.path(page, params) ??
    // Unreachable: the key type and the route table are both total. It stays
    // because `PageRouter.path()` answers `string | undefined` by its own
    // signature, and the totality cannot be proved through it.
    HILOS_PAGE_ROUTES[HilosPages.DASHBOARD]
  )
}

/** Resolves a page key and route params to a path, or to nothing. */
export type HilosPathResolver = (
  page: string,
  params?: Record<string, string>,
) => string | undefined

/** A resolved breadcrumb link: the page it names, its caption, and its target. */
export interface HilosCrumb {
  /** The page key the crumb names; also the list key a port renders it under. */
  page: string
  /** The visible label. */
  label: string
  /**
   * The path the crumb navigates to, absent when the route map has no address
   * for the page. A port draws such a link as plain text: the chain has to stay
   * whole, and a link that goes nowhere is worse than none.
   */
  to?: string
}

/** A resolved subsection card: a crumb plus the lead and icon the card shows. */
export interface HilosAdminChild extends HilosCrumb {
  /** The card's one-line description. */
  lead: string
  /** Bootstrap icon name (`bi-*`), or null when the catalog gives the card none. */
  icon: string | null
  /** The path the card navigates to; a card without one is not rendered at all. */
  to: string
}

/** A resolved tab of the owner's row: the page it opens, its caption, and its target. */
export interface HilosPageTabLink extends HilosPageCrumb {
  /** The path the tab navigates to; a tab without one is not drawn at all. */
  to: string
}

/**
 * One transition a page head offers as a button: the page it opens and the
 * caption it shows — a navigation, not a callback or an action. The head
 * resolves it with `resolvePath(action.page, action.params ?? currentParams)`
 * and draws no button when that gives no address. The caption and the entity's
 * name never take part in the URL.
 */
export interface HilosPageHeadAction {
  /** The page key the button opens. */
  page: string
  /** The visible caption. */
  label: string
  /**
   * The target's whole route context, used instead of the current route params
   * rather than laid over them; absent, the current params are used as they are.
   */
  params?: Record<string, string>
}

/**
 * Resolve a breadcrumb chain to links. Every link the chain carries is kept,
 * with or without a target — dropping one would renumber the ancestry and put
 * the visitor somewhere they are not.
 *
 * @param crumbs The chain the page answered with, root first.
 * @param params The current route params, so a deep link's crumbs stay in context.
 * @param resolvePath Resolves a page key to its path.
 */
export function hilosCrumbLinks(
  crumbs: readonly HilosPageCrumb[],
  params: Record<string, string>,
  resolvePath: HilosPathResolver,
): HilosCrumb[] {
  return crumbs.map((crumb) => {
    const to = resolvePath(crumb.page, params)

    return to === undefined
      ? { page: crumb.page, label: crumb.label }
      : { page: crumb.page, label: crumb.label, to }
  })
}

/**
 * Resolve the trail a server 404 carries to links. The refused page's params
 * belong to the place that is not there, so every ancestor is resolved without
 * any: a link leads to a section or a list, never back into the missing record.
 * An ancestor the route map has no address for stays text in its place — no
 * other address stands in for it — and the requested page, last, is always
 * text. A trail without a single working ancestor link resolves to nothing, so
 * no row is drawn.
 *
 * @param crumbs The trail the refusal carried, root first, or none.
 * @param resolvePath Resolves a page key to its path.
 */
export function hilosRefusalCrumbLinks(
  crumbs: readonly HilosPageCrumb[],
  resolvePath: HilosPathResolver,
): HilosCrumb[] {
  const requested = crumbs.at(-1)
  if (requested === undefined) return []

  const ancestors = hilosCrumbLinks(crumbs.slice(0, -1), {}, resolvePath)
  if (!ancestors.some((crumb) => crumb.to !== undefined)) return []

  return [...ancestors, { page: requested.page, label: requested.label }]
}

/**
 * Resolve subsection cards to links, dropping every card the route map has no
 * address for. A card is a target and nothing else, so one without a path is not
 * a card — this is where a child whose route needs a param the current route
 * does not carry falls out, the per-item detail page reached from a list.
 *
 * @param children The cards the page answered with, in catalog order.
 * @param params The current route params, so a card stays in the page's context.
 * @param resolvePath Resolves a page key to its path.
 */
export function hilosChildLinks(
  children: readonly HilosPageChild[],
  params: Record<string, string>,
  resolvePath: HilosPathResolver,
): HilosAdminChild[] {
  return children.flatMap((child) => {
    const to = resolvePath(child.page, params)

    return to === undefined
      ? []
      : [
          {
            page: child.page,
            label: child.label,
            lead: child.lead,
            icon: child.icon,
            to,
          },
        ]
  })
}

/**
 * Resolve the owner's tab row to links in the order the page answered with,
 * dropping every tab the route map has no address for — a page not built in
 * this view layer, or one whose route needs a param the current route does not
 * carry. A tab is a target and nothing else, so one without a path is not a tab.
 *
 * @param tabs The owner's tabs the page answered with, owner first.
 * @param params The current route params, so every tab opens the same instance.
 * @param resolvePath Resolves a page key to its path.
 */
export function hilosTabLinks(
  tabs: readonly HilosPageCrumb[],
  params: Record<string, string>,
  resolvePath: HilosPathResolver,
): HilosPageTabLink[] {
  return tabs.flatMap((tab) => {
    const to = resolvePath(tab.page, params)

    return to === undefined ? [] : [{ page: tab.page, label: tab.label, to }]
  })
}

/** A dashboard section whose cards have addresses in this application. */
export interface HilosDashboardLinkSection {
  /** The section's visible heading. */
  title: string
  /** The section's lead. */
  description: string
  /** Cards in catalog order, each with an address. */
  items: HilosAdminChild[]
}

/**
 * Resolve dashboard cards, dropping cards without addresses and empty sections.
 *
 * @param sections The dashboard's sections, in catalog order.
 * @param resolvePath Resolves a page key to its path.
 */
export function hilosDashboardLinks(
  sections: readonly HilosDashboardSection[],
  resolvePath: HilosPathResolver,
): HilosDashboardLinkSection[] {
  return sections.flatMap((section) => {
    const items = hilosChildLinks(section.items, {}, resolvePath)

    return items.length === 0 ? [] : [{ ...section, items }]
  })
}
