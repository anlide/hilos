import { test, expect } from '../test.js'
import {
  watchClientDocument,
  expectPageReady,
  gotoPage,
} from '../../../../../framework/frontend/e2e/index.js'

// spec-owner: demo — Chat supplies the Terms page and configured copyright holder.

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

test('the © mark opens what a content page knows about itself and stays off other pages', async ({
  page,
}) => {
  await gotoPage(expect, page, '/terms')

  const copyrightMark = page.getByRole('button', {
    name: /^© \d{4}(–\d{4})? Hilos Chat$/,
  })
  await expect(copyrightMark).toBeVisible()
  await copyrightMark.click()

  const aboutDialog = page.getByRole('dialog', { name: 'About this page' })
  await expect(aboutDialog).toBeVisible()
  await expect(aboutDialog.getByTestId('page-about-holder')).toHaveText(
    'Hilos Chat',
  )
  await expect(aboutDialog.getByTestId('page-about-created')).toHaveText(/\S/)
  await expect(aboutDialog.getByTestId('page-about-modified')).toHaveText(/\S/)

  await page.keyboard.press('Escape')
  await expect(aboutDialog).toBeHidden()

  const document = await watchClientDocument(page)
  try {
    await page.getByTestId('nav-brand').click()
    await expect.poll(() => new URL(page.url()).pathname).toBe('/')
    await expectPageReady(expect, page)
    await document.unchanged()
    await expect(page.getByTestId('footer-copyright')).toHaveCount(0)
  } finally {
    await document.dispose()
  }
})
