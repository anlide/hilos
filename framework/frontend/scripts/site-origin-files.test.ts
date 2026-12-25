// The address step of a static build against a real tmp dir: what it replaces in
// robots.txt and sitemap.xml, and that a refusal writes neither file. The expected
// texts are written out in full, so a byte changed elsewhere in a file shows.
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, beforeEach, expect, it } from 'vitest'

import { applySiteOrigin } from './site-origin-files.mjs'

const ROBOTS = `User-agent: *
Allow: /
Sitemap: https://localhost/sitemap.xml
`

const SITEMAP = `<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url><loc>https://localhost/</loc></url>
  <url><loc>https://localhost/about</loc></url>
</urlset>
`

let dir: string

beforeEach(() => {
  dir = mkdtempSync(join(tmpdir(), 'hilos-site-origin-'))
})

afterEach(() => {
  rmSync(dir, { recursive: true, force: true })
})

function write(name: string, text: string): void {
  writeFileSync(join(dir, name), text)
}

function read(name: string): string {
  return readFileSync(join(dir, name), 'utf8')
}

it('puts the address into the Sitemap line and every loc, and keeps the rest', () => {
  write('robots.txt', ROBOTS)
  write('sitemap.xml', SITEMAP)

  applySiteOrigin(dir, 'https://www.example.org')

  expect(read('robots.txt')).toBe(`User-agent: *
Allow: /
Sitemap: https://www.example.org/sitemap.xml
`)
  expect(read('sitemap.xml')).toBe(`<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url><loc>https://www.example.org/</loc></url>
  <url><loc>https://www.example.org/about</loc></url>
</urlset>
`)
})

// The two addresses of the custom-port pair in
// framework/tests/Fixtures/installation-origins.json: either may be listed first.
it('writes the address it is given, a port included', () => {
  const written = [
    'https://app.example.org:8443',
    'https://www.example.org',
  ].map((origin) => {
    write('robots.txt', ROBOTS)
    write('sitemap.xml', SITEMAP)
    applySiteOrigin(dir, origin)
    return {
      sitemapLine: read('robots.txt').split('\n')[2],
      locs: read('sitemap.xml').match(/<loc>[^<]*<\/loc>/g),
    }
  })

  expect(written).toEqual([
    {
      sitemapLine: 'Sitemap: https://app.example.org:8443/sitemap.xml',
      locs: [
        '<loc>https://app.example.org:8443/</loc>',
        '<loc>https://app.example.org:8443/about</loc>',
      ],
    },
    {
      sitemapLine: 'Sitemap: https://www.example.org/sitemap.xml',
      locs: [
        '<loc>https://www.example.org/</loc>',
        '<loc>https://www.example.org/about</loc>',
      ],
    },
  ])
})

it('refuses an output without robots.txt by name', () => {
  write('sitemap.xml', SITEMAP)

  expect(() => applySiteOrigin(dir, 'https://www.example.org')).toThrow(
    `cannot read ${join(dir, 'robots.txt')}, expected a file with 'https://localhost/'`,
  )
  expect(read('sitemap.xml')).toBe(SITEMAP)
})

it('refuses an output without sitemap.xml by name', () => {
  write('robots.txt', ROBOTS)

  expect(() => applySiteOrigin(dir, 'https://www.example.org')).toThrow(
    `cannot read ${join(dir, 'sitemap.xml')}, expected a file with 'https://localhost/'`,
  )
  expect(read('robots.txt')).toBe(ROBOTS)
})

it('refuses a file without the placeholder address and writes neither', () => {
  const foreign = SITEMAP.replaceAll('https://localhost/', 'https://other/')
  write('robots.txt', ROBOTS)
  write('sitemap.xml', foreign)

  expect(() => applySiteOrigin(dir, 'https://www.example.org')).toThrow(
    `${join(dir, 'sitemap.xml')} has no 'https://localhost/' to replace`,
  )
  expect(read('robots.txt')).toBe(ROBOTS)
  expect(read('sitemap.xml')).toBe(foreign)
})
