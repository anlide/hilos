import type { Expect } from '@playwright/test'

/**
 * Verify that the built `robots.txt` and `sitemap.xml` advertise the public
 * surface on the expected primary origin.
 *
 * `robots.txt` must match the exact three-line payload with a trailing newline,
 * and every `<loc>` entry in `sitemap.xml` (sorted as full elements, without
 * deduplication) must match the five public routes on `primary`.
 *
 * @param expect The calling spec's Playwright expect.
 * @param primary The expected primary origin (scheme, host, and optional port), without a trailing slash.
 * @param robots Raw response text of `/robots.txt`.
 * @param sitemap Raw response text of `/sitemap.xml`.
 */
export function expectCrawlerFiles(
  expect: Expect,
  primary: string,
  robots: string,
  sitemap: string,
): void {
  expect(robots).toBe(
    `User-agent: *\nAllow: /\nSitemap: ${primary}/sitemap.xml\n`,
  )
  expect(sitemap.match(/<loc>[^<]*<\/loc>/g)?.sort()).toEqual([
    `<loc>${primary}/</loc>`,
    `<loc>${primary}/about</loc>`,
    `<loc>${primary}/license</loc>`,
    `<loc>${primary}/privacy</loc>`,
    `<loc>${primary}/terms</loc>`,
  ])
}
