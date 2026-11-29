// Shared horizontal placement for browser popups in the SDK views.

/** The popup edge to align with the matching edge of its anchor. */
export type PopupSide = 'start' | 'end'

/** The minimum gap to leave at each inline edge of the available space. */
export const POPUP_EDGE_GAP_PX = 8

/**
 * Place a popup on the logical inline axis. Try the preferred alignment, then
 * the opposite one, then shift the preferred placement to fit the boundary.
 *
 * @param input The anchor and boundary in inline coordinates, the popup's
 * width, and the preferred alignment.
 * @returns The popup's inline start in the same coordinates.
 */
export function placePopup(input: {
  anchor: { start: number; end: number }
  size: number
  boundary: { start: number; end: number }
  side: PopupSide
}): number {
  const { anchor, size, boundary, side } = input
  const firstStart = boundary.start + POPUP_EDGE_GAP_PX
  const lastStart = boundary.end - POPUP_EDGE_GAP_PX - size
  if (lastStart < firstStart) return firstStart

  const endAligned = anchor.end - size
  const preferred = side === 'start' ? anchor.start : endAligned
  const opposite = side === 'start' ? endAligned : anchor.start
  if (preferred >= firstStart && preferred <= lastStart) return preferred
  if (opposite >= firstStart && opposite <= lastStart) return opposite
  return Math.min(Math.max(preferred, firstStart), lastStart)
}

/**
 * Place an open popup immediately, then keep its inline inset current as the
 * window or popup resizes. Bind before revealing or focusing the popup.
 *
 * @param popup The mounted, visible popup to measure and position.
 * @param anchor The element whose inline edge the popup aligns with.
 * @param side The preferred alignment along the inline axis.
 * @returns An idempotent release function for the listeners and inline inset.
 */
export function bindPopupPlacement(
  popup: HTMLElement,
  anchor: HTMLElement,
  side: PopupSide,
): () => void {
  const document = popup.ownerDocument
  const view = document.defaultView
  if (!view) return () => {}

  let released = false
  const update = (): void => {
    if (released) return
    const viewportWidth = document.documentElement.clientWidth
    let left = 0
    let right = viewportWidth
    for (
      let parent = popup.parentElement;
      parent;
      parent = parent.parentElement
    ) {
      if (view.getComputedStyle(parent).overflowX === 'visible') continue
      const clientLeft = parent.getBoundingClientRect().left + parent.clientLeft
      left = Math.max(left, clientLeft)
      right = Math.min(right, clientLeft + parent.clientWidth)
    }

    const rtl = view.getComputedStyle(popup).direction === 'rtl'
    const anchorRect = anchor.getBoundingClientRect()
    const start = placePopup({
      anchor: rtl
        ? { start: -anchorRect.right, end: -anchorRect.left }
        : { start: anchorRect.left, end: anchorRect.right },
      size: popup.getBoundingClientRect().width,
      boundary: rtl
        ? { start: -right, end: -left }
        : { start: left, end: right },
      side,
    })

    let origin = rtl ? -viewportWidth : 0
    const parent = popup.offsetParent
    if (parent) {
      // The inset is in the containing block's padding box. Its viewport
      // position moves with the block's own horizontal scroll.
      const parentLeft = parent.getBoundingClientRect().left
      const paddingLeft = parentLeft + parent.clientLeft - parent.scrollLeft
      origin = rtl ? -(paddingLeft + parent.clientWidth) : paddingLeft
    }
    popup.style.setProperty('--hilos-popup-start', `${start - origin}px`)
  }

  update()
  view.addEventListener('resize', update)
  const observer =
    typeof globalThis.ResizeObserver === 'function'
      ? new globalThis.ResizeObserver(update)
      : undefined
  observer?.observe(popup, { box: 'border-box' })

  return () => {
    if (released) return
    released = true
    view.removeEventListener('resize', update)
    observer?.disconnect()
    popup.style.removeProperty('--hilos-popup-start')
  }
}
