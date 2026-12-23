import { test, expect } from '../test.js'
import { readFile } from 'node:fs/promises'

// SSG (build-and-docker.md): the public footer pages are prerendered to static
// HTML through React's static server renderer, so a crawler — or any no-JS
// fetch — sees the page content without running the SPA. nginx serves
// <route>.html for the public routes and falls back to the SPA shell for the
// app's own deep links. These checks fetch the raw HTML (request, not a
// browser), so they assert the prerendered markup itself.

test('the public pages and crawler files are served prerendered', async ({
  request,
}) => {
  await test.step('a public page is prerendered with its content and title', async () => {
    const res = await request.get('/about')
    expect(res.status()).toBe(200)
    const html = await res.text()
    // The About prose is in the served HTML, before any JavaScript runs.
    expect(html).toContain('Hilos Tasks is a demonstration')
    // The support block is behavior, and it is in the served HTML too: the plate
    // and its button render on a machine with no browser, inert until the SPA mounts.
    expect(html).toContain('Support the project')
    expect(html).toMatch(/<title>About[^<]*<\/title>/)
  })

  await test.step('the project license is prerendered as exact text', async () => {
    const res = await request.get('/license')
    expect(res.status()).toBe(200)
    const html = await res.text()
    const projectLicenseText = await readFile(
      new URL('../../../LICENSE', import.meta.url),
      'utf8',
    )
    // SSR may serialize quotes as text or as &quot;; compare the response with the
    // complete source text after normalizing that HTML representation.
    expect(html.replaceAll('&quot;', '"')).toContain(projectLicenseText)
  })

  await test.step('robots.txt and sitemap.xml advertise the public surface', async () => {
    const robots = await request.get('/robots.txt')
    expect(robots.status()).toBe(200)
    // Every address is the first one of the stand's HILOS_ORIGINS.
    expect(await robots.text()).toBe(
      'User-agent: *\nAllow: /\nSitemap: https://tasks-nginx-test/sitemap.xml\n',
    )

    const sitemap = await request.get('/sitemap.xml')
    expect(sitemap.status()).toBe(200)
    expect((await sitemap.text()).match(/<loc>[^<]*<\/loc>/g)?.sort()).toEqual([
      '<loc>https://tasks-nginx-test/</loc>',
      '<loc>https://tasks-nginx-test/about</loc>',
      '<loc>https://tasks-nginx-test/license</loc>',
      '<loc>https://tasks-nginx-test/privacy</loc>',
      '<loc>https://tasks-nginx-test/terms</loc>',
    ])
  })
})

test('an app deep link cold-loads the SPA shell, not a prerender', async ({
  request,
}) => {
  const res = await request.get('/hilos')
  expect(res.status()).toBe(200)
  // The SPA shell: an empty mount point the client fills, with no prerendered
  // content — the authed area is never forced through the prerender path.
  expect(await res.text()).toContain('<div id="app"></div>')
})
