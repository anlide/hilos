// Put the site's own address into the crawler files a static build copied into its
// output. A project whose `public/` holds robots.txt and sitemap.xml keeps them
// with a placeholder address, and the build replaces it in the copies only.
//
// Everything here is filesystem-only — no environment, no argv — so the CLI wrapper
// (apply-site-origin.mjs) stays thin and the rule is unit-testable against a real
// tmp dir.

import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

/** The address the files under `public/` are written with. */
export const SITE_ORIGIN_PLACEHOLDER = 'https://localhost'

/** The files that name the site's address, relative to the build output. */
export const SITE_ORIGIN_FILES = ['robots.txt', 'sitemap.xml']

/**
 * Replace the placeholder address with the site's own in every crawler file of a
 * build output. Both files are read and checked before either is written, so a
 * refusal leaves the output as it was.
 *
 * @param {string} distDir The build output directory.
 * @param {string} origin The site's address, without a trailing slash.
 */
export function applySiteOrigin(distDir, origin) {
  const placeholder = `${SITE_ORIGIN_PLACEHOLDER}/`
  const outputs = SITE_ORIGIN_FILES.map((name) => {
    const path = join(distDir, name)
    let source
    try {
      source = readFileSync(path, 'utf8')
    } catch (cause) {
      throw new Error(
        `site origin: cannot read ${path}, expected a file with '${placeholder}'`,
        { cause },
      )
    }
    if (!source.includes(placeholder)) {
      throw new Error(`site origin: ${path} has no '${placeholder}' to replace`)
    }
    return { path, text: source.replaceAll(placeholder, `${origin}/`) }
  })
  for (const { path, text } of outputs) writeFileSync(path, text)
}
