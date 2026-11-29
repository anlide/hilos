import { test, expect } from '../test.js'
import {
  watchClientDocument,
  expectPageReady,
  gotoPage,
} from '../../../../../framework/frontend/e2e/index.js'

const PUBLIC_PAGES = [
  {
    page: 'hilos_privacy',
    path: '/privacy',
    title: 'Privacy',
    source: 'footer',
  },
  {
    page: 'hilos_terms',
    path: '/terms',
    title: 'Terms',
    source: 'site-map',
  },
  {
    page: 'hilos_license',
    path: '/license',
    title: 'License',
    source: 'site-map',
  },
  {
    page: 'hilos_about',
    path: '/about',
    title: 'About',
    source: 'site-map',
  },
] as const

// The footer and its Site map open framework pages over the live socket without
// reloading the document.
test('the footer and its site map open the framework public pages without a reload', async ({
  page,
}) => {
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  await gotoPage(expect, page, '/')
  await expect(page.getByTestId('conn-state')).toHaveText('connected')
  const loadsAfterColdLoad = fullLoads
  const document = await watchClientDocument(page)

  try {
    // Privacy is direct; the other public pages are listed in the Site map.
    for (const publicPage of PUBLIC_PAGES) {
      if (publicPage.source === 'site-map') {
        await page.getByTestId('footer-site-map').click()
        const siteMapLink = page.getByTestId(`site-map-link-${publicPage.page}`)
        await expect(siteMapLink).toBeVisible()
        await siteMapLink.click()
        await expect(page.getByRole('dialog')).toBeHidden()
      } else {
        await page.getByTestId(`footer-link-${publicPage.page}`).click()
      }
      await expectPageReady(expect, page)

      const heading = page.getByRole('heading', { level: 1 })
      await expect(heading).toHaveCount(1)
      await expect(heading).toHaveText(publicPage.title)
      await expect
        .poll(() => new URL(page.url()).pathname)
        .toBe(publicPage.path)
      await expect(page.getByTestId('conn-state')).toHaveText('connected')
      await document.unchanged()
      expect(fullLoads).toBe(loadsAfterColdLoad)
    }

    await page.getByTestId('footer-site-map').click()
    const statusLink = page.getByTestId('site-map-link-status')
    await expect(statusLink).toBeVisible()
    await statusLink.click()
    await expect(page.getByRole('dialog')).toBeHidden()
    await expectPageReady(expect, page)

    const heading = page.getByRole('heading', { level: 1 })
    await expect(heading).toHaveCount(1)
    await expect(page).toHaveTitle('Status · Hilos Chat')
    await expect.poll(() => new URL(page.url()).pathname).toBe('/status')
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterColdLoad)
  } finally {
    await document.dispose()
  }
})
