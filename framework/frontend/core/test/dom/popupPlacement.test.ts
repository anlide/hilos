// @vitest-environment happy-dom

import { afterEach, describe, expect, it, vi } from 'vitest'

import { bindPopupPlacement, placePopup } from '../../src/dom/popupPlacement.js'

const INSET = '--hilos-popup-start'
let unbind: (() => void) | undefined

afterEach(() => {
  unbind?.()
  unbind = undefined
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  document.body.replaceChildren()
})

describe('placePopup', () => {
  const boundary = { start: 0, end: 200 }

  it('aligns the popup end with the anchor end when both sides fit', () => {
    const anchor = { start: 80, end: 120 }
    expect(placePopup({ anchor, size: 60, boundary, side: 'end' })).toBe(60)
  })

  it('flips to start when end alignment crosses the start edge', () => {
    const anchor = { start: 20, end: 40 }
    expect(placePopup({ anchor, size: 60, boundary, side: 'end' })).toBe(20)
  })

  it('flips to end when start alignment crosses the end edge', () => {
    const anchor = { start: 160, end: 180 }
    expect(placePopup({ anchor, size: 60, boundary, side: 'start' })).toBe(120)
  })

  it('shifts the preferred alignment inward when neither side fits', () => {
    const anchor = { start: 80, end: 120 }
    expect(placePopup({ anchor, size: 130, boundary, side: 'end' })).toBe(8)
    expect(placePopup({ anchor, size: 130, boundary, side: 'start' })).toBe(62)
  })

  it('leaves the start gap when the popup exceeds the available width', () => {
    const anchor = { start: 80, end: 120 }
    expect(placePopup({ anchor, size: 185, boundary, side: 'start' })).toBe(8)
  })
})

function mountPopup() {
  const styles = document.createElement('style')
  styles.textContent = `
    html, body, div { overflow-x: visible; }
    .clipping-parent { overflow-x: auto; }
    .rtl-popup { direction: rtl; }
  `
  const parent = document.createElement('div')
  const anchor = document.createElement('button')
  const popup = document.createElement('div')
  parent.append(anchor, popup)
  document.body.append(styles, parent)

  const viewportWidth = vi.spyOn(document.documentElement, 'clientWidth', 'get')
  viewportWidth.mockReturnValue(375)
  // happy-dom does not lay out the popup or provide its offsetParent.
  Object.defineProperty(popup, 'offsetParent', { value: parent })
  Object.defineProperties(parent, {
    clientLeft: { value: 4 },
    clientWidth: { value: 200 },
  })
  vi.spyOn(parent, 'getBoundingClientRect').mockReturnValue(
    new DOMRect(100, 0, 208, 80),
  )
  const anchorRect = vi.spyOn(anchor, 'getBoundingClientRect')
  anchorRect.mockReturnValue(new DOMRect(180, 0, 24, 20))
  const popupRect = vi.spyOn(popup, 'getBoundingClientRect')
  popupRect.mockReturnValue(new DOMRect(0, 0, 100, 60))

  return { parent, anchor, popup, viewportWidth, anchorRect, popupRect }
}

describe('bindPopupPlacement', () => {
  it('places the popup synchronously in the client area of a scrolling ancestor', () => {
    vi.stubGlobal('ResizeObserver', undefined)
    const { parent, anchor, popup, anchorRect } = mountPopup()
    parent.classList.add('clipping-parent')
    parent.scrollLeft = 12
    anchorRect.mockReturnValue(new DOMRect(280, 0, 24, 20))

    unbind = bindPopupPlacement(popup, anchor, 'start')

    // The client edge is 304, so the popup starts at 196. The scrolled
    // padding edge is 92, making the inset 104.
    expect(popup.style.getPropertyValue(INSET)).toBe('104px')
  })

  it('aligns the left edges of the popup and anchor in RTL', () => {
    const { anchor, popup } = mountPopup()
    popup.classList.add('rtl-popup')

    unbind = bindPopupPlacement(popup, anchor, 'end')

    expect(popup.style.getPropertyValue(INSET)).toBe('24px')
  })

  it('repositions on window resize and releases the inset and listener', () => {
    const { anchor, popup, viewportWidth, anchorRect } = mountPopup()
    unbind = bindPopupPlacement(popup, anchor, 'start')
    expect(popup.style.getPropertyValue(INSET)).toBe('76px')

    viewportWidth.mockReturnValue(225)
    window.dispatchEvent(new Event('resize'))
    expect(popup.style.getPropertyValue(INSET)).toBe('0px')

    unbind()
    expect(popup.style.getPropertyValue(INSET)).toBe('')
    anchorRect.mockClear()
    window.dispatchEvent(new Event('resize'))
    expect(anchorRect).not.toHaveBeenCalled()
    expect(popup.style.getPropertyValue(INSET)).toBe('')
  })

  it('tracks border-box resizes and disconnects the observer once', () => {
    const { anchor, popup, anchorRect, popupRect } = mountPopup()
    anchorRect.mockReturnValue(new DOMRect(343, 0, 24, 20))
    popupRect.mockReturnValue(new DOMRect(0, 0, 160, 60))

    const observe = vi.fn()
    const disconnect = vi.fn()
    let resizePopup: (() => void) | undefined
    vi.stubGlobal(
      'ResizeObserver',
      class {
        constructor(update: () => void) {
          resizePopup = update
        }

        observe = observe
        disconnect = disconnect
      },
    )

    unbind = bindPopupPlacement(popup, anchor, 'end')
    expect(observe).toHaveBeenCalledExactlyOnceWith(popup, {
      box: 'border-box',
    })
    // The containing block's padding edge is at 104.
    expect(popup.style.getPropertyValue(INSET)).toBe('103px')

    // Add 12px borders while keeping the content width at 160.
    popupRect.mockReturnValue(new DOMRect(0, 0, 184, 84))
    resizePopup?.()
    expect(popup.style.getPropertyValue(INSET)).toBe('79px')

    unbind()
    unbind()
    expect(disconnect).toHaveBeenCalledTimes(1)
    popupRect.mockClear()
    resizePopup?.()
    expect(popupRect).not.toHaveBeenCalled()
    expect(popup.style.getPropertyValue(INSET)).toBe('')
  })
})
