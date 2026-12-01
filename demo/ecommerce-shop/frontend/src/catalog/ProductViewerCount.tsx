import { PRODUCT_COUNT_VARIANTS } from './productCountVariants.js'

/** The surface whose wording describes the product viewer count. */
export type ProductViewerSurface = 'shop' | 'admin'

interface ProductViewerCountProps {
  /** The last viewer count, when the current card has one. */
  readonly count: number | undefined
  /** The shop excludes its own viewer. The admin Overview shows the total. */
  readonly surface: ProductViewerSurface
  /** Whether the surface currently shows the reading. */
  readonly visible?: boolean
}

/**
 * Format the viewer count wording for the given surface.
 *
 * @param count The non-negative viewer count.
 * @param surface The surface whose wording applies.
 */
export function viewerCountLabel(count: number, surface: ProductViewerSurface) {
  const shop = surface === 'shop'
  if (count === 0) {
    return `${shop ? 'Nobody else' : 'Nobody'} is looking at it now`
  }
  const singular = shop ? 'other is' : 'person is'
  const plural = shop ? 'others are' : 'people are'
  return (
    <>
      <span className="font-monospace">{count}</span>{' '}
      {count === 1 ? singular : plural} looking at it now
    </>
  )
}

function ViewerIcon() {
  return <i className="bi bi-eye me-1 text-body-secondary" aria-hidden="true" />
}

/** A visible viewer count with the wording of the surface that shows it. */
export function ProductViewerCount({
  count,
  surface,
  visible = true,
}: ProductViewerCountProps) {
  if (!visible) return null

  const label = count !== undefined ? viewerCountLabel(count, surface) : null

  return (
    <span className="hilos-stack mw-100 text-break">
      {PRODUCT_COUNT_VARIANTS.map((variant) => (
        <span key={variant} className="invisible" aria-hidden="true" inert>
          <ViewerIcon />
          {viewerCountLabel(variant, surface)}
        </span>
      ))}
      <span data-id="product-viewer-count" aria-hidden="true">
        {label !== null && <ViewerIcon />}
        {label ?? '—'}
      </span>
    </span>
  )
}
