import { describe, expect, it, vi } from 'vitest'
import { createSignal, ScopeManager, type PageError } from '@hilos/core/base'

import {
  openShopWirePage,
  readShopWireContract,
} from '../../wireContract/shopWireContract.js'
import { scopes as shopScopes } from '../../../src/bootstrap/session.js'
import { PAGE_CATEGORY } from '../../../src/pages/keys.js'
import { router } from '../../../src/pages/routes.js'
import {
  createCategoryPage,
  resolveCategoryDetails,
} from '../../../src/views/Category/categoryPage.js'
import { createCategoryProductsTable } from '../../../src/views/Category/categoryProductsTable.js'

vi.mock(
  import('../../../src/bootstrap/connection.js'),
  async (importOriginal) => {
    const { shopWireConnectionExports } =
      await import('../../wireContract/shopWireContract.js')
    return shopWireConnectionExports(await importOriginal())
  },
)

const category = {
  id: 7,
  slug: 'кімнатні-рослини',
  name: 'Houseplants',
  description: 'Plants for a sunny windowsill.',
}

describe('resolveCategoryDetails', () => {
  it('reads the snapshot for a decoded non-ASCII route slug', () => {
    const route = router.match(`/category/${encodeURIComponent(category.slug)}`)

    expect(resolveCategoryDetails(category, route.params.slug)).toEqual(
      category,
    )
  })

  it('rejects a snapshot for a different slug', () => {
    expect(resolveCategoryDetails(category, 'bouquets')).toBeNull()
  })

  it('rejects a malformed snapshot or an invalid category id', () => {
    const invalidSnapshots = [
      undefined,
      [],
      { ...category, id: 0 },
      { ...category, id: -1 },
      { ...category, id: 1.5 },
      { ...category, id: '7' },
      { ...category, slug: undefined },
      { ...category, name: false },
      { ...category, description: undefined },
    ]

    for (const snapshot of invalidSnapshots) {
      expect(resolveCategoryDetails(snapshot, category.slug)).toBeNull()
    }
  })
})

describe('createCategoryPage', () => {
  it('keeps the accepted card during a move and drops it on departure or refusal', () => {
    const scopes = new ScopeManager()
    const opening = scopes.openPage(PAGE_CATEGORY)
    opening.data.set('category', category)
    const originalRoute = router.match(
      `/category/${encodeURIComponent(category.slug)}`,
    )
    const currentRoute = createSignal(originalRoute)
    const pageError = createSignal<PageError | null>(null)
    const leaveListeners = new Set<() => void>()
    const { details, watchDetails } = createCategoryPage(scopes, {
      currentRoute,
      pageError,
      pageLoading: createSignal(false),
      onLeave(listener) {
        leaveListeners.add(listener)
        return () => leaveListeners.delete(listener)
      },
    })
    const stop = watchDetails()

    try {
      currentRoute.set(router.match('/category/renamed'))
      expect(details.get()).toEqual(category)

      // An ordinary revisit to the former address must wait for its own answer.
      for (const listener of leaveListeners) listener()
      currentRoute.set(originalRoute)
      expect(details.get()).toBeNull()

      const next = scopes.openPage(PAGE_CATEGORY)
      next.data.set('category', category)
      expect(details.get()).toEqual(category)
      currentRoute.set(router.match('/category/renamed'))
      const renamed = { ...category, name: 'Renamed', slug: 'renamed' }
      next.data.set('category', renamed)
      expect(details.get()).toEqual(renamed)

      pageError.set({
        httpCode: 404,
        errorCode: 'not_found',
        title: 'Page Not Found',
        message: 'The page you are looking for does not exist.',
      })
      expect(details.get()).toBeNull()
    } finally {
      stop()
    }
  })
})

it('reads the category card and product window in the category wire contract', async () => {
  await readShopWireContract('page/category.json').prove({
    guest: (contractCase) => {
      const route = router.match('/category/roses')
      const { socket, pages, close } = openShopWirePage(shopScopes)
      const { details, watchDetails } = createCategoryPage(shopScopes, {
        currentRoute: createSignal(route),
        pageError: createSignal<PageError | null>(null),
        pageLoading: createSignal(false),
        onLeave: () => () => undefined,
      })
      const stop = watchDetails()
      const table = createCategoryProductsTable(PAGE_CATEGORY, 1)
      try {
        pages.subscribe(PAGE_CATEGORY, route.params)
        table.start()
        socket.emit('message', { data: contractCase.text })

        expect(details.get()).toEqual({
          id: 1,
          slug: 'roses',
          name: 'Roses',
          description: 'Flowers of the case',
        })
        expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
          {
            id: 2,
            slug: 'rose',
            name: 'Rose',
            pictureUrl: '/_hilos/file?id=21002&variant=catalog_tile&v=2ad0d060',
            pictureAlt: '',
            kind: 'stock',
            price: 100,
            units: 0,
            availability: 'out_of_stock',
          },
        ])
      } finally {
        stop()
        table.dispose()
        close()
      }
    },
  })
})
