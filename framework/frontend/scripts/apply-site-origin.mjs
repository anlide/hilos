// The `build` step of a project whose crawler files are static assets: write the
// site's address, the first entry of HILOS_ORIGINS, into the copies of robots.txt
// and sitemap.xml inside the build output. It stands right after the build that
// copies them; the sources under `public/` stay as they are.
//
// Usage: node apply-site-origin.mjs <dist>
// Runs after prebuild-sdk.mjs, which builds the package it imports.

import console from 'node:console'
import process from 'node:process'

import { resolveSiteOrigin } from '../prerender/dist/index.js'
import { SITE_ORIGIN_FILES, applySiteOrigin } from './site-origin-files.mjs'

const distDir = process.argv[2]
if (distDir === undefined) {
  throw new Error('usage: node apply-site-origin.mjs <dist>')
}

const origin = resolveSiteOrigin()
applySiteOrigin(distDir, origin)
console.log(`site origin: ${origin} in ${SITE_ORIGIN_FILES.join(', ')}`)
