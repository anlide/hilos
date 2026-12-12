import { describe, expect, it, vi } from 'vitest'

import { createHilosRouter } from '../../src/routing/HilosRouter.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { createPageRouter } from '../../src/routing/PageRouter.js'
import { createPageViewState } from '../../src/routing/pageViewState.js'
import { hilosRoutedPages } from '../../src/routing/routedPages.js'
import {
  hilosPublicPageTitle,
  hilosSiteMapView,
} from '../../src/routing/siteMap.js'
import { createSignal } from '../../src/state/signal.js'

const publicTitles = [
  [HilosPages.TERMS, 'Terms'],
  [HilosPages.PRIVACY, 'Privacy'],
  [HilosPages.LICENSE, 'License'],
  [HilosPages.ABOUT, 'About'],
  [HilosPages.PUBLIC_CONTACTS, 'Contacts'],
  [HilosPages.PUBLIC_STATUS, 'Status'],
  [HilosPages.TERMS_HISTORY, 'Terms · Revision history'],
  [HilosPages.PRIVACY_HISTORY, 'Privacy · Revision history'],
  [HilosPages.LICENSE_DEPENDENCIES, 'License · Dependencies'],
] as const

describe('hilosPublicPageTitle', () => {
  it.each(publicTitles)('titles %s as %s', (page, title) => {
    expect(hilosPublicPageTitle(page)).toBe(title)
  })

  it('leaves an admin page to its own title sources', () => {
    expect(hilosPublicPageTitle(HilosPages.STATUS)).toBeUndefined()
  })
})

describe('hilosSiteMapView', () => {
  const publicPages = publicTitles.map(([page]) => page)

  it('resolves the six rows in two groups when every page is mounted', () => {
    const groups = hilosSiteMapView(new Set(publicPages))

    expect(
      groups.map(({ label, rows }) => [
        label,
        rows.map(({ main, second }) => [main.page, second?.page ?? null]),
      ]),
    ).toEqual([
      [
        'Legal',
        [
          [HilosPages.TERMS, HilosPages.TERMS_HISTORY],
          [HilosPages.PRIVACY, HilosPages.PRIVACY_HISTORY],
          [HilosPages.LICENSE, HilosPages.LICENSE_DEPENDENCIES],
        ],
      ],
      [
        'About',
        [
          [HilosPages.ABOUT, null],
          [HilosPages.PUBLIC_CONTACTS, null],
          [HilosPages.PUBLIC_STATUS, null],
        ],
      ],
    ])
    expect(groups[0].rows[0]).toEqual({
      main: {
        page: HilosPages.TERMS,
        label: 'Terms',
        title: 'Terms',
        href: '/terms',
      },
      second: {
        page: HilosPages.TERMS_HISTORY,
        label: 'Revision history',
        title: 'Terms · Revision history',
        href: '/terms/history',
      },
    })
  })

  it('keeps the About and Contacts rows when Status is unmounted', () => {
    const routed = new Set(publicPages)
    routed.delete(HilosPages.PUBLIC_STATUS)

    const [, about] = hilosSiteMapView(routed)
    expect(about.rows.map(({ main }) => main.page)).toEqual([
      HilosPages.ABOUT,
      HilosPages.PUBLIC_CONTACTS,
    ])
  })

  it('keeps Terms without its second link when Revision history is unmounted', () => {
    const routed = new Set(publicPages)
    routed.delete(HilosPages.TERMS_HISTORY)

    const [legal] = hilosSiteMapView(routed)
    expect(legal.rows[0].main.page).toBe(HilosPages.TERMS)
    expect(legal.rows[0].second).toBeNull()
  })

  it('hides a second page when its main page is unmounted', () => {
    const routed = new Set(publicPages)
    routed.delete(HilosPages.TERMS)

    const [legal] = hilosSiteMapView(routed)
    expect(legal.rows.map(({ main }) => main.page)).toEqual([
      HilosPages.PRIVACY,
      HilosPages.LICENSE,
    ])
  })

  it('drops the About group when none of About, Contacts or Status is mounted', () => {
    const routed = new Set(publicPages)
    routed.delete(HilosPages.ABOUT)
    routed.delete(HilosPages.PUBLIC_CONTACTS)
    routed.delete(HilosPages.PUBLIC_STATUS)

    expect(hilosSiteMapView(routed).map(({ label }) => label)).toEqual([
      'Legal',
    ])
  })
})

it('publishes the outlet view keys on setPages and clears them on dispose', () => {
  const router = createHilosRouter(
    createPageRouter({}),
    {
      pageLoading: createSignal(false),
      pageError: createSignal(null),
      pageIdentity: createSignal(undefined),
      dashboardSections: createSignal(undefined),
      subscribe: vi.fn(),
      unsubscribe: vi.fn(),
      refuseUnbuilt: vi.fn(),
      clearPageError: vi.fn(),
      denyCurrentPage: vi.fn(),
      awaitPageAnswer: vi.fn(),
    },
    {
      pathname: () => '/',
      pushState: vi.fn(),
      replaceState: vi.fn(),
      onPopState: () => vi.fn(),
    },
  )
  const view = () => 'page'
  const state = createPageViewState<typeof view>(router)

  try {
    expect(hilosRoutedPages.get().size).toBe(0)
    state.setPages({ [HilosPages.TERMS]: view, project: view })
    expect(hilosRoutedPages.get()).toEqual(
      new Set([HilosPages.TERMS, 'project']),
    )
    state.setPages({ [HilosPages.ABOUT]: view })
    expect(hilosRoutedPages.get()).toEqual(new Set([HilosPages.ABOUT]))
  } finally {
    state.dispose()
  }
  expect(hilosRoutedPages.get().size).toBe(0)
})
