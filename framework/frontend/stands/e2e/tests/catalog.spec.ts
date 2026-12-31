import type { Page } from '@playwright/test'

import { openTableFixture } from '../../../e2e/table.js'
import { pages } from '../stand.js'
import { expect, test } from '../test.js'

// spec-owner: stand — the catalog of the built stand pages, no product involved

/** What a page cannot be drawn or run without. */
const RESOURCE_TYPES = ['script', 'stylesheet', 'font']

/** Collect every script, stylesheet and font that failed; a 304 is not a failure. */
function watchFailedResources(page: Page): string[] {
  const failed: string[] = []
  page.on('response', (response) => {
    const type = response.request().resourceType()
    if (RESOURCE_TYPES.includes(type) && response.status() >= 400)
      failed.push(`${response.status()} ${response.url()}`)
  })
  page.on('requestfailed', (request) => {
    if (RESOURCE_TYPES.includes(request.resourceType()))
      failed.push(`${request.failure()?.errorText} ${request.url()}`)
  })
  return failed
}

/** Wait until the page is on screen and no stylesheet or font is still on its way. */
async function expectLoaded(page: Page): Promise<void> {
  await expect(page.getByRole('main')).toBeVisible()
  await page.waitForLoadState('load')
  await page.evaluate(async () => {
    await document.fonts.ready
  })
}

for (const { sdk, component, path } of pages) {
  test(`the catalog opens ${path}, and the page survives F5`, async ({
    page,
  }) => {
    const failed = watchFailedResources(page)

    await openTableFixture(expect, page, '/', 'component-stands-catalog')
    await page.getByTestId(`stand-${sdk}-${component}`).click()
    await expect(page).toHaveURL(path)
    await expectLoaded(page)

    await page.reload()
    await expectLoaded(page)

    expect(failed).toEqual([])
  })
}
