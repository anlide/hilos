import type {
  Expect,
  Locator,
  Page,
  PlaywrightTestArgs,
  PlaywrightTestOptions,
  PlaywrightWorkerArgs,
  PlaywrightWorkerOptions,
  TestType,
} from '@playwright/test'

import {
  fitsInScrollport,
  fitsWithoutSidewaysScroll,
  watchTop,
} from './geometry.js'
import {
  scrollWithGesture,
  type ScrollGestureResult,
  type ScrollGestureSource,
} from './scrollGesture.js'
import { openTableFixture } from './table.js'

// The modal's own geometry stand, checked at the three widths of the norm: the
// only proof here is that nothing is cut off and nothing moves. A long body
// scrolls inside the dialog with its head and foot on screen, and a line with
// no place to break wraps instead of scrolling anything sideways. A wheel or a
// finger moves only the open dialog's body, never the page behind it, until
// the last layer closes. Where the dialog stands among other layers, how it
// looks and its exact positions are not checked.

/** The two ways a person scrolls: a mouse wheel and one finger. */
const SOURCES: readonly ScrollGestureSource[] = ['mouse', 'touch']

/** How far one gesture asks the content to scroll, in CSS pixels. */
const GESTURE_PX = 120

/**
 * Open the stand and the modal on it.
 *
 * @param expect The spec's expect.
 * @param page The browser page.
 * @param path The built fixture address.
 * @returns The open dialog.
 */
async function openModal(
  expect: Expect,
  page: Page,
  path: string,
): Promise<Locator> {
  await openTableFixture(expect, page, path, 'modal-geometry-fixture')
  await page.getByTestId('modal-geometry-open').click()
  const dialog = page.getByRole('dialog')
  await expect(dialog).toBeVisible()

  return dialog
}

/**
 * Refuse a gesture that found no scroll container around its target, or did
 * not move it down.
 *
 * @param expect The spec's expect.
 * @param gesture The gesture made over a dialog's long body.
 */
function expectContentScrolledDown(
  expect: Expect,
  gesture: ScrollGestureResult,
): void {
  if (gesture.contentBefore === null || gesture.contentAfter === null) {
    throw new Error('the gesture found no scroll container around its target')
  }
  expect(gesture.contentAfter.y).toBeGreaterThan(gesture.contentBefore.y)
}

/**
 * One pass of a person over the stand with one device: scroll the page, open
 * the modal and a second one over it, scroll at their heads, edges and bodies,
 * close both, and scroll the page again.
 *
 * @param expect The spec's expect.
 * @param page The browser page.
 * @param path The built fixture address.
 * @param source The device every gesture of the pass is made with.
 */
async function scrollThroughModalLayers(
  expect: Expect,
  page: Page,
  path: string,
  source: ScrollGestureSource,
): Promise<void> {
  await openTableFixture(expect, page, path, 'modal-geometry-fixture')
  const fixture = page.getByTestId('modal-geometry-fixture')
  const firstPageScroll = await scrollWithGesture(page, fixture, {
    source,
    deltaY: GESTURE_PX,
  })
  expect(firstPageScroll.documentAfter.y).toBeGreaterThan(
    firstPageScroll.documentBefore.y,
  )
  const resting = firstPageScroll.documentAfter
  const headingTop = await watchTop(page.getByRole('heading', { level: 1 }))

  /** Make a gesture the open layers must keep from the page behind them. */
  const keepsPageStill = async (
    target: Locator,
    deltaY: number,
    at: 'center' | 'top-left',
  ): Promise<ScrollGestureResult> => {
    const gesture = await scrollWithGesture(page, target, {
      source,
      deltaY,
      at,
    })
    expect(gesture.documentBefore).toEqual(resting)
    expect(gesture.documentAfter).toEqual(resting)
    await headingTop.unchanged()

    return gesture
  }

  await page.getByTestId('modal-geometry-open').click()
  const lower = page.getByRole('dialog', { name: 'Why the run failed' })
  await expect(lower).toBeVisible()
  const lowerHeading = lower.getByRole('heading', {
    name: 'Why the run failed',
  })
  await keepsPageStill(lowerHeading, -GESTURE_PX, 'center')
  await keepsPageStill(lower, -GESTURE_PX, 'top-left')
  const output = lower.getByTestId('modal-geometry-output')
  expectContentScrolledDown(
    expect,
    await keepsPageStill(output, GESTURE_PX, 'center'),
  )
  // A programmatic scroll only brings the body to its edge; the proof is the
  // native gesture past that edge.
  await lower.getByTestId('modal-geometry-body-start').scrollIntoViewIfNeeded()
  await keepsPageStill(output, -GESTURE_PX, 'center')
  await lower.getByTestId('modal-geometry-body-end').scrollIntoViewIfNeeded()
  await keepsPageStill(output, GESTURE_PX, 'center')

  await lower.getByTestId('modal-geometry-nested-open').click()
  const nested = page.getByRole('dialog', { name: 'Nested details' })
  await expect(nested).toBeVisible()
  await keepsPageStill(
    nested.getByRole('heading', { name: 'Nested details' }),
    -GESTURE_PX,
    'center',
  )
  await keepsPageStill(nested, -GESTURE_PX, 'top-left')
  expectContentScrolledDown(
    expect,
    await keepsPageStill(
      nested.getByTestId('modal-geometry-nested-output'),
      GESTURE_PX,
      'center',
    ),
  )

  await nested.getByTestId('modal-geometry-nested-close').click()
  await expect(nested).toBeHidden()
  await keepsPageStill(lowerHeading, -GESTURE_PX, 'center')

  await lower.getByTestId('modal-geometry-close').click()
  await expect(lower).toBeHidden()
  expect(
    await page.evaluate(() => ({ x: window.scrollX, y: window.scrollY })),
  ).toEqual(resting)
  await headingTop.unchanged()
  const lastPageScroll = await scrollWithGesture(page, fixture, {
    source,
    deltaY: GESTURE_PX,
  })
  expect(lastPageScroll.documentBefore).toEqual(resting)
  expect(lastPageScroll.documentAfter.y).toBeGreaterThan(resting.y)
}

/**
 * Register the modal checks with the local runner that mounts each SDK.
 *
 * @param test The spec's test runner.
 * @param expect The spec's expect.
 * @param path The built fixture address, defaulting to the demo entry.
 */
export function registerModalGeometryScenarios<
  TestArgs extends PlaywrightTestArgs & PlaywrightTestOptions,
  WorkerArgs extends PlaywrightWorkerArgs & PlaywrightWorkerOptions,
>(
  test: TestType<TestArgs, WorkerArgs>,
  expect: Expect,
  path = '/__modal_geometry/index.html',
): void {
  test('a long body scrolls inside the dialog while its head and foot stay on screen', async ({
    page,
  }) => {
    const dialog = await openModal(expect, page, path)
    expect(
      await page.evaluate(
        () => document.documentElement.scrollHeight > window.innerHeight,
      ),
    ).toBe(true)
    const heading = dialog.getByRole('heading', {
      name: 'Why the run failed',
    })
    const closeButton = dialog.getByTestId('modal-geometry-close')
    for (const control of [
      heading,
      dialog.getByTestId('modal-close'),
      dialog.getByTestId('modal-copy'),
      closeButton,
    ]) {
      await fitsInScrollport(control)
    }
    const end = dialog.getByTestId('modal-geometry-body-end')
    await expect(end).not.toBeInViewport()
    const headingTop = await watchTop(heading)
    const closeButtonTop = await watchTop(closeButton)
    await end.scrollIntoViewIfNeeded()
    await fitsInScrollport(end)
    await expect(heading).toBeVisible()
    await expect(closeButton).toBeVisible()
    await headingTop.unchanged()
    await closeButtonTop.unchanged()
  })

  test('an unbroken line wraps instead of scrolling the dialog sideways', async ({
    page,
  }) => {
    const dialog = await openModal(expect, page, path)
    await fitsWithoutSidewaysScroll(dialog.getByTestId('modal-geometry-output'))
  })

  test.describe('under a finger', () => {
    // hasTouch is a Playwright option. A generic TestType does not show it
    // to test.use, even though the constraint already requires those options.
    const withTouch = test as TestType<
      PlaywrightTestArgs & PlaywrightTestOptions,
      PlaywrightWorkerArgs & PlaywrightWorkerOptions
    >
    withTouch.use({ hasTouch: true })

    test('wheel and touch scroll only the open modal until its last layer closes', async ({
      page,
    }) => {
      for (const source of SOURCES) {
        await test.step(`by ${source}`, async () => {
          await scrollThroughModalLayers(expect, page, path, source)
        })
      }
    })
  })
}
