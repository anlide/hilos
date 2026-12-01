// @vitest-environment happy-dom

import { act } from 'react'
import { createRoot, type Root } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  DEFAULT_SKELETON_DELAY_MS,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
  USER_ENTITY_TYPE,
  bindAdminAccess,
  bindPageScope,
  createHilosRouter,
  ingest,
  pageResponseSchema,
  pageSubscriptionErrorSchema,
  type ConnectionState,
  type HilosConnection,
} from '@hilos/core/base'
import { HilosRouterContext, HilosView } from '@hilos/react/base'

import { connection } from '../../src/bootstrap/connection.js'
import { scopes } from '../../src/bootstrap/session.js'
import {
  ProductCountAnnouncements,
  ProductCountRegions,
} from '../../src/catalog/ProductCountRegions.js'
import { ADMIN_PRODUCT_DATA } from '../../src/catalog/adminProductCard.js'
import { ADMIN_PRODUCT_CATEGORIES_LIST } from '../../src/catalog/catalog.js'
import { PRODUCT_CARTS_DATA } from '../../src/catalog/productCarts.js'
import { PAGE_ADMIN_PRODUCT, PAGE_PRODUCT } from '../../src/pages/keys.js'
import { router as routes } from '../../src/pages/routes.js'
import { type AdminProduct as AdminProductRecord } from '../../src/types/AdminProduct.js'
import AdminProduct from '../../src/views/AdminProduct/AdminProduct.js'
import { createAdminProductPageResponseMatcher } from '../../src/views/AdminProduct/adminProductPage.js'
import Product from '../../src/views/Product/Product.js'
import ProductSkeleton from '../../src/views/Product/ProductSkeleton.js'
import { createProductPageResponseMatcher } from '../../src/views/Product/productPage.js'
import { type ProductDetails } from '../../src/views/Product/types/ProductDetails.js'

const wire = vi.hoisted(() => {
  const listeners = new Map<string, Set<(payload: unknown) => void>>()
  const connection = {
    state: 'connected' as ConnectionState,
    reconnectDragging: false,
    send: vi.fn<HilosConnection['send']>(() => true),
    sendAction: vi.fn<HilosConnection['sendAction']>(() => true),
    forgetPageFrames: () => {},
    tableWindowDescriptors: () => ({}),
    on(event: string, listener: (payload: unknown) => void) {
      const members = listeners.get(event) ?? new Set()
      members.add(listener)
      listeners.set(event, members)
      return () => members.delete(listener)
    },
  }
  function emit(event: string, payload: unknown): void {
    for (const listener of listeners.get(event) ?? []) listener(payload)
  }
  return {
    connection,
    listeners,
    emit,
    changeState(state: ConnectionState) {
      connection.state = state
      emit('state', state)
    },
  }
})

vi.mock('../../src/bootstrap/connection.js', async () => {
  const { ActionLifecycle } = await import('@hilos/core/base')
  return {
    connection: wire.connection,
    actions: new ActionLifecycle(wire.connection as unknown as HilosConnection),
  }
})

const FIRST_SHOP_PRODUCT: ProductDetails = {
  id: 8,
  slug: 'ceramic-pot',
  name: 'Ceramic pot',
  kind: 'stock',
  price: 41000,
  description: 'Glazed ceramic with a drainage hole.',
  pictureUrl: '/pictures/pot.webp',
  units: 42,
  availability: 'in_stock',
  categoryName: 'Pots & planters',
  categorySlug: 'pots',
}

const SECOND_SHOP_PRODUCT: ProductDetails = {
  ...FIRST_SHOP_PRODUCT,
  id: 9,
  slug: 'clay-pot',
  name: 'Clay pot',
}

const FIRST_ADMIN_PRODUCT: AdminProductRecord = {
  productId: 7,
  name: 'Blue vase',
  slug: 'blue-vase',
  kind: 'unique',
  price: 210050,
  categoryId: 2,
  description: 'Made by hand.',
  pictureUrl: '/pictures/blue-vase-lg.webp',
  pictureFileId: 16,
  editVersion: 'a'.repeat(64),
  stock: { units: 1, warehouses: 1, warehouseId: 5 },
  viewerCount: 3,
}

const SECOND_ADMIN_PRODUCT: AdminProductRecord = {
  ...FIRST_ADMIN_PRODUCT,
  productId: 8,
  name: 'Clay jug',
  slug: 'clay-jug',
  viewerCount: 0,
}

const CATEGORIES = [{ id: 2, name: 'Vases', position: 1 }]
const ADMIN_ID = 1

const release: (() => void)[] = []
let root: Root | undefined
let container: HTMLElement

function projectFrame(type: string, data: unknown): void {
  wire.emit('projectSignal', { type, data })
}

function shopPageFrame(data: Record<string, unknown>): void {
  projectFrame(
    SIGNAL_TYPE_PAGE_RESPONSE,
    pageResponseSchema.parse({
      page: PAGE_PRODUCT,
      payload: { data },
    }),
  )
}

function adminPageFrame(
  data: Record<string, unknown>,
  withCategories = false,
): void {
  projectFrame(
    SIGNAL_TYPE_PAGE_RESPONSE,
    pageResponseSchema.parse({
      page: PAGE_ADMIN_PRODUCT,
      payload: {
        data,
        ...(withCategories
          ? {
              lists: {
                [ADMIN_PRODUCT_CATEGORIES_LIST]: {
                  items: CATEGORIES.map((category) => ({
                    itemKey: category.id,
                    slots: { categories: category },
                  })),
                },
              },
            }
          : {}),
      },
    }),
  )
}

function adminDeletedFrame(): void {
  projectFrame(
    SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
    pageSubscriptionErrorSchema.parse({
      page: PAGE_ADMIN_PRODUCT,
      httpCode: 404,
      errorCode: 'not_found',
      title: 'Page Not Found',
      message: 'The page you are looking for does not exist.',
      transitionMessage: 'It was deleted just now.',
    }),
  )
}

function signInAsAdmin(): void {
  ingest(
    scopes.session,
    {
      data: { adminViewMode: true },
      entities: { currentUser: { id: ADMIN_ID, admin: true } },
    },
    {
      entityTypes: { currentUser: USER_ENTITY_TYPE },
    },
  )
}

function queryRegions(host: ParentNode) {
  const viewers = host.querySelectorAll(
    '[data-id="product-viewer-count-status"]',
  )
  const carts = host.querySelectorAll('[data-id="product-cart-count-status"]')
  expect(viewers).toHaveLength(1)
  expect(carts).toHaveLength(1)
  return {
    viewer: viewers[0] as HTMLSpanElement,
    cart: carts[0] as HTMLSpanElement,
  }
}

function expectSingleAnnouncementSource(
  host: ParentNode,
  viewerRegion: HTMLSpanElement,
  cartRegion: HTMLSpanElement,
): void {
  expect(viewerRegion.getAttribute('role')).toBe('status')
  expect(viewerRegion.getAttribute('aria-live')).toBe('polite')
  expect(cartRegion.getAttribute('role')).toBe('status')
  expect(cartRegion.getAttribute('aria-live')).toBe('polite')

  const viewerVisible = host.querySelector('[data-id="product-viewer-count"]')
  const cartVisible = host.querySelector('[data-id="product-cart-count"]')
  for (const visible of [viewerVisible, cartVisible]) {
    if (!visible) continue
    expect(visible.getAttribute('aria-hidden')).toBe('true')
    expect(visible.closest('[role="status"], [aria-live]')).toBeNull()
    expect(visible.querySelector('[role="status"], [aria-live]')).toBeNull()
  }

  const politeStatuses = [
    ...host.querySelectorAll('[role="status"][aria-live="polite"]'),
  ].filter((node) => node.textContent !== '')
  for (const node of politeStatuses) {
    expect([viewerRegion, cartRegion]).toContain(node)
  }
}

async function mountOutlet(initialPath: string) {
  const pages = bindPageScope(connection, scopes, {
    pageResponseMatchers: new Map([
      [PAGE_PRODUCT, createProductPageResponseMatcher(scopes)],
      [PAGE_ADMIN_PRODUCT, createAdminProductPageResponseMatcher(scopes)],
    ]),
  })
  let path = initialPath
  const router = createHilosRouter(routes, pages, {
    pathname: () => path,
    pushState: (next) => {
      path = next
    },
    replaceState: (next) => {
      path = next
    },
    onPopState: () => () => {},
  })
  router.start()
  release.push(() => router.stop())
  pages.releaseOnSession()
  await act(async () => {
    root!.render(
      <HilosRouterContext.Provider value={router}>
        <ProductCountRegions>
          <HilosView
            pages={{
              [PAGE_PRODUCT]: Product,
              [PAGE_ADMIN_PRODUCT]: AdminProduct,
            }}
            pageSkeletons={{
              [PAGE_PRODUCT]: ProductSkeleton,
            }}
          />
        </ProductCountRegions>
      </HilosRouterContext.Provider>,
    )
  })
  return { pages, router }
}

beforeEach(() => {
  vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true)
  wire.connection.send.mockClear()
  wire.connection.sendAction.mockClear()
  wire.changeState('connected')
  container = document.body.appendChild(document.createElement('div'))
  root = createRoot(container)
})

afterEach(async () => {
  await act(async () => {
    root?.unmount()
    wire.changeState('disconnected')
  })
  root = undefined
  for (const stop of release.splice(0).reverse()) stop()
  wire.listeners.delete('projectSignal')
  scopes.dropPage()
  container.remove()
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('permanent product count live regions', () => {
  it('keeps the same empty regions across storefront load, skeleton, independent updates, and route change', async () => {
    vi.useFakeTimers()
    const { router } = await mountOutlet(`/product/${FIRST_SHOP_PRODUCT.slug}`)

    const { viewer, cart } = queryRegions(container)
    expectSingleAnnouncementSource(container, viewer, cart)
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')
    expect(
      container.querySelector('[data-id="hilos-page-skeleton"]'),
    ).toBeNull()

    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_SKELETON_DELAY_MS)
    })
    expect(
      container.querySelector('[data-id="hilos-page-skeleton"]'),
    ).not.toBeNull()
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')

    await act(async () => {
      shopPageFrame({
        product: FIRST_SHOP_PRODUCT,
        productViewers: {
          slug: FIRST_SHOP_PRODUCT.slug,
          otherViewerCount: 2,
        },
        [PRODUCT_CARTS_DATA]: {
          productId: FIRST_SHOP_PRODUCT.id,
          slug: FIRST_SHOP_PRODUCT.slug,
          cartCount: 1,
        },
      })
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('2 others are looking at it now')
    expect(cart.textContent).toBe('In 1 cart')
    expect(
      container.querySelector('[data-id="product-viewer-count"]')?.textContent,
    ).toBe('2 others are looking at it now')
    expect(
      container.querySelector('[data-id="product-cart-count"]')?.textContent,
    ).toBe('In 1 cart')
    expectSingleAnnouncementSource(container, viewer, cart)

    const viewerChildBeforeCartUpdate = viewer.firstChild
    await act(async () => {
      shopPageFrame({
        [PRODUCT_CARTS_DATA]: {
          productId: FIRST_SHOP_PRODUCT.id,
          slug: FIRST_SHOP_PRODUCT.slug,
          cartCount: 0,
        },
      })
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('2 others are looking at it now')
    expect(viewer.firstChild).toBe(viewerChildBeforeCartUpdate)
    expect(cart.textContent).toBe('In nobody’s cart yet')

    const cartChildBeforeViewerUpdate = cart.firstChild
    await act(async () => {
      shopPageFrame({
        productViewers: {
          slug: FIRST_SHOP_PRODUCT.slug,
          otherViewerCount: 0,
        },
      })
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('Nobody else is looking at it now')
    expect(cart.textContent).toBe('In nobody’s cart yet')
    expect(cart.firstChild).toBe(cartChildBeforeViewerUpdate)

    await act(async () => {
      router.navigate(`/product/${SECOND_SHOP_PRODUCT.slug}`)
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')

    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_SKELETON_DELAY_MS)
    })
    expect(
      container.querySelector('[data-id="hilos-page-skeleton"]'),
    ).not.toBeNull()
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')

    await act(async () => {
      shopPageFrame({
        product: SECOND_SHOP_PRODUCT,
        productViewers: {
          slug: SECOND_SHOP_PRODUCT.slug,
          otherViewerCount: 0,
        },
        [PRODUCT_CARTS_DATA]: {
          productId: SECOND_SHOP_PRODUCT.id,
          slug: SECOND_SHOP_PRODUCT.slug,
          cartCount: 0,
        },
      })
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('Nobody else is looking at it now')
    expect(cart.textContent).toBe('In nobody’s cart yet')
    expectSingleAnnouncementSource(container, viewer, cart)

    const replacedViewerChild = viewer.firstChild
    const replacedCartChild = cart.firstChild
    const replacementProduct: ProductDetails = {
      ...SECOND_SHOP_PRODUCT,
      id: SECOND_SHOP_PRODUCT.id + 1,
    }
    await act(async () => {
      shopPageFrame({
        product: replacementProduct,
        productViewers: {
          slug: replacementProduct.slug,
          otherViewerCount: 0,
        },
        [PRODUCT_CARTS_DATA]: {
          productId: replacementProduct.id,
          slug: replacementProduct.slug,
          cartCount: 0,
        },
      })
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('Nobody else is looking at it now')
    expect(cart.textContent).toBe('In nobody’s cart yet')
    expect(viewer.firstChild).not.toBe(replacedViewerChild)
    expect(cart.firstChild).not.toBe(replacedCartChild)
  })

  it('keeps the same empty regions across admin Overview load, skeleton, updates, route change, and deletion refusal', async () => {
    vi.useFakeTimers()
    signInAsAdmin()
    release.push(bindAdminAccess(scopes))

    const { router } = await mountOutlet(
      routes.path(PAGE_ADMIN_PRODUCT, {
        productId: String(FIRST_ADMIN_PRODUCT.productId),
      })!,
    )

    const { viewer, cart } = queryRegions(container)
    expectSingleAnnouncementSource(container, viewer, cart)
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')
    expect(
      container.querySelector('[data-id="hilos-page-skeleton"]'),
    ).toBeNull()

    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_SKELETON_DELAY_MS)
    })
    expect(
      container.querySelector('[data-id="hilos-page-skeleton"]'),
    ).not.toBeNull()
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')

    await act(async () => {
      adminPageFrame(
        {
          [ADMIN_PRODUCT_DATA]: FIRST_ADMIN_PRODUCT,
          [PRODUCT_CARTS_DATA]: {
            productId: FIRST_ADMIN_PRODUCT.productId,
            cartCount: 2,
          },
        },
        true,
      )
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('3 people are looking at it now')
    expect(cart.textContent).toBe('In 2 carts')
    expect(
      container.querySelector('[data-id="product-viewer-count"]')?.textContent,
    ).toBe('3 people are looking at it now')
    expect(
      container.querySelector('[data-id="product-cart-count"]')?.textContent,
    ).toBe('In 2 carts')
    expectSingleAnnouncementSource(container, viewer, cart)

    const viewerChildBeforeCartUpdate = viewer.firstChild
    await act(async () => {
      adminPageFrame({
        [PRODUCT_CARTS_DATA]: {
          productId: FIRST_ADMIN_PRODUCT.productId,
          cartCount: 0,
        },
      })
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('3 people are looking at it now')
    expect(viewer.firstChild).toBe(viewerChildBeforeCartUpdate)
    expect(cart.textContent).toBe('In nobody’s cart yet')

    const cartChildBeforeViewerUpdate = cart.firstChild
    await act(async () => {
      adminPageFrame({
        [ADMIN_PRODUCT_DATA]: {
          ...FIRST_ADMIN_PRODUCT,
          viewerCount: 0,
        },
      })
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('Nobody is looking at it now')
    expect(cart.textContent).toBe('In nobody’s cart yet')
    expect(cart.firstChild).toBe(cartChildBeforeViewerUpdate)

    await act(async () => {
      router.navigate(
        routes.path(PAGE_ADMIN_PRODUCT, {
          productId: String(SECOND_ADMIN_PRODUCT.productId),
        })!,
      )
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')

    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_SKELETON_DELAY_MS)
    })
    expect(
      container.querySelector('[data-id="hilos-page-skeleton"]'),
    ).not.toBeNull()
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')

    await act(async () => {
      adminPageFrame(
        {
          [ADMIN_PRODUCT_DATA]: SECOND_ADMIN_PRODUCT,
          [PRODUCT_CARTS_DATA]: {
            productId: SECOND_ADMIN_PRODUCT.productId,
            cartCount: 0,
          },
        },
        true,
      )
    })
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('Nobody is looking at it now')
    expect(cart.textContent).toBe('In nobody’s cart yet')
    expectSingleAnnouncementSource(container, viewer, cart)

    await act(async () => {
      container
        .querySelector<HTMLButtonElement>('[data-id="admin-product-edit-open"]')
        ?.click()
    })
    expect(document.querySelector('[role="dialog"]')).not.toBeNull()

    await act(async () => {
      adminDeletedFrame()
    })
    expect(document.querySelector('[role="dialog"]')).not.toBeNull()
    expect(queryRegions(container)).toEqual({ viewer, cart })
    expect(viewer.textContent).toBe('')
    expect(cart.textContent).toBe('')
  })

  it('renders nothing before regions are provided', () => {
    act(() => {
      root!.render(
        <ProductCountAnnouncements
          surface="shop"
          productId={FIRST_SHOP_PRODUCT.id}
          viewerCount={2}
          cartCount={1}
        />,
      )
    })
    expect(container.textContent).toBe('')
    expect(container.querySelector('[role="status"], [aria-live]')).toBeNull()
  })
})
