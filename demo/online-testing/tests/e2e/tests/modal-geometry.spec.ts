import { registerModalGeometryScenarios } from '../../../../../framework/frontend/e2e/modalGeometryScenarios.js'
import { openTableFixture } from '../../../../../framework/frontend/e2e/table.js'
import { expect, test } from '../test.js'

// spec-owner: stand — the modal geometry fixture, no product involved

const SCREENS = [
  { width: 1440, height: 900 },
  { width: 768, height: 1024 },
  { width: 375, height: 667 },
] as const

for (const screen of SCREENS) {
  test.describe(`modal geometry at ${screen.width}`, () => {
    test.use({ viewport: screen, colorScheme: 'light' })
    registerModalGeometryScenarios(test, expect)

    if (screen.width === 1440) {
      test('a fixed dialog stays fully in the viewport over a scrolled ancestor', async ({
        page,
      }) => {
        await openTableFixture(
          expect,
          page,
          '/__modal_geometry/index.html',
          'modal-geometry-fixture',
        )
        const ancestor = page.getByTestId('modal-geometry-ancestor')
        // The box sits below the page. Scrolling the button would return this
        // ancestor to the top, so the box is brought up and then scrolled.
        await ancestor.scrollIntoViewIfNeeded()
        await ancestor.evaluate((node) => {
          node.scrollTop = node.scrollHeight
        })
        expect(
          await ancestor.evaluate((node) => node.scrollTop),
        ).toBeGreaterThan(0)

        const openShort = page.getByTestId('modal-geometry-ancestor-open')
        await expect(openShort).toBeEnabled()
        await openShort.click({ scroll: 'none' })
        expect(
          await ancestor.evaluate((node) => node.scrollTop),
        ).toBeGreaterThan(0)
        const dialog = page.getByRole('dialog', { name: 'Short notice' })
        // fitsInScrollport intersects every overflow ancestor, so this scrolled
        // box would count as clipping a layer the viewport still shows whole.
        await expect(dialog).toBeInViewport({ ratio: 1 })
      })
    }
  })
}
