import {
  createContext,
  useContext,
  useMemo,
  useState,
  type ReactNode,
} from 'react'
import { createPortal } from 'react-dom'

import { cartCountLabel } from './ProductCartCount.js'
import {
  viewerCountLabel,
  type ProductViewerSurface,
} from './ProductViewerCount.js'

interface ProductCountContainers {
  readonly viewer: HTMLSpanElement | null
  readonly cart: HTMLSpanElement | null
}

const ProductCountRegionsContext = createContext<ProductCountContainers>({
  viewer: null,
  cart: null,
})

interface ProductCountRegionsProps {
  /** The routed application content that publishes product counts. */
  readonly children: ReactNode
}

/** Props for publishing a product card's live viewer and cart announcements. */
export interface ProductCountAnnouncementsProps {
  /** The surface whose wording applies to the viewer count. */
  readonly surface: ProductViewerSurface
  /** The current product ID, keyed into the portals so product switches re-announce equal counts. */
  readonly productId: number
  /** The current viewer count, or undefined before a valid reading arrives. */
  readonly viewerCount: number | undefined
  /** The current cart count, or undefined before a valid reading arrives. */
  readonly cartCount: number | undefined
  /** Whether the surface currently exposes the counts. */
  readonly visible?: boolean
}

/**
 * Permanent polite live regions for product viewer and cart counts.
 *
 * Mounted once in the application shell outside HilosView so screen readers
 * observe mutations inside stable DOM nodes across lazy loads, skeletons,
 * route changes, and errors.
 *
 * @param props The children rendered inside the shell context.
 */
export function ProductCountRegions({ children }: ProductCountRegionsProps) {
  const [viewer, setViewer] = useState<HTMLSpanElement | null>(null)
  const [cart, setCart] = useState<HTMLSpanElement | null>(null)
  const containers = useMemo(() => ({ viewer, cart }), [viewer, cart])

  return (
    <ProductCountRegionsContext.Provider value={containers}>
      <span
        ref={setViewer}
        className="visually-hidden"
        data-id="product-viewer-count-status"
        role="status"
        aria-live="polite"
      />
      <span
        ref={setCart}
        className="visually-hidden"
        data-id="product-cart-count-status"
        role="status"
        aria-live="polite"
      />
      {children}
    </ProductCountRegionsContext.Provider>
  )
}

/**
 * Portal the active product card's viewer and cart count texts into the shell's
 * permanent live regions.
 *
 * @param props The surface, product identity, current counts, and visibility.
 */
export function ProductCountAnnouncements({
  surface,
  productId,
  viewerCount,
  cartCount,
  visible = true,
}: ProductCountAnnouncementsProps) {
  const containers = useContext(ProductCountRegionsContext)
  const viewerLabel =
    visible && viewerCount !== undefined
      ? viewerCountLabel(viewerCount, surface)
      : null
  const cartLabel =
    visible && cartCount !== undefined ? cartCountLabel(cartCount) : null

  return (
    <>
      {containers.viewer
        ? createPortal(
            viewerLabel,
            containers.viewer,
            `${surface}:${productId}:viewer`,
          )
        : null}
      {containers.cart
        ? createPortal(
            cartLabel,
            containers.cart,
            `${surface}:${productId}:cart`,
          )
        : null}
    </>
  )
}
