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

import { fitsInScrollport, fitsWithoutSidewaysScroll } from './geometry.js'
import { openTableFixture } from './table.js'

async function checkEdges(
  expect: Expect,
  page: Page,
  check: (row: Locator) => Promise<void>,
): Promise<void> {
  await openTableFixture(
    expect,
    page,
    '/__popup_geometry/index.html',
    'popup-geometry-fixture',
  )
  for (const edge of ['end', 'start']) {
    await check(page.getByTestId(`popup-geometry-${edge}`))
  }
}

async function checkPopup(expect: Expect, popup: Locator): Promise<void> {
  await expect(popup).toBeVisible()
  await fitsWithoutSidewaysScroll(popup)
  await popup.scrollIntoViewIfNeeded()
  await fitsInScrollport(popup)
}

/** Register the popup checks with the local runner that mounts each SDK. */
export function registerPopupGeometryScenarios<
  TestArgs extends PlaywrightTestArgs & PlaywrightTestOptions,
  WorkerArgs extends PlaywrightWorkerArgs & PlaywrightWorkerOptions,
>(test: TestType<TestArgs, WorkerArgs>, expect: Expect): void {
  test('the theme menu stays whole on screen at either edge', async ({
    page,
  }) => {
    await checkEdges(expect, page, async (row) => {
      await row.getByTestId('nav-theme').press('ArrowDown')
      const menu = row.getByTestId('nav-theme-menu')
      await checkPopup(expect, menu)
      await page.keyboard.press('Escape')
      await expect(menu).toBeHidden()
    })
  })

  test('the language menu stays whole on screen at either edge', async ({
    page,
  }) => {
    await checkEdges(expect, page, async (row) => {
      await row.getByTestId('nav-language').press('ArrowDown')
      const menu = row.getByTestId('nav-language-menu')
      await checkPopup(expect, menu)
      await page.keyboard.press('Escape')
      await expect(menu).toBeHidden()
    })
  })

  test('the date-range filter stays whole on screen at either edge', async ({
    page,
  }) => {
    await checkEdges(expect, page, async (row) => {
      const filters = row.getByTestId('hilos-table-filters-open').filter({
        visible: true,
      })
      let surface = row
      let filterId = 'hilos-table-filter-from'
      if (await filters.isVisible()) {
        await filters.click()
        surface = page.getByRole('dialog', { name: 'Filters', exact: true })
        filterId += '-modal'
      }
      const toggle = surface.getByTestId(filterId)
      await toggle.click()
      const popup = surface.getByTestId(`${filterId}-from`).locator('..')
      await checkPopup(expect, popup)
      await toggle.press('Escape')
      await expect(popup).toBeHidden()
      if (await surface.getByTestId('hilos-table-filters-done').isVisible()) {
        await surface.getByTestId('hilos-table-filters-done').click()
      }
    })
  })

  test('the date picker panel stays whole on screen at either edge', async ({
    page,
  }) => {
    await checkEdges(expect, page, async (row) => {
      await row
        .getByRole('button', { name: 'Open calendar', exact: true })
        .click()
      const panel = row.getByRole('dialog')
      await checkPopup(expect, panel)
      await page.keyboard.press('Escape')
      await expect(panel).toBeHidden()
    })
  })
}
