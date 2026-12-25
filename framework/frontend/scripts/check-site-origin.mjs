// The last `prebuild` check of a project whose build writes the site's address —
// a Vite SSR build that prerenders, or a static Angular build: refuse a missing or
// malformed HILOS_ORIGINS before the bundler empties `dist`. The step that writes
// the address reads the same list, but only after the build has already replaced
// the served files.
//
// Usage: node check-site-origin.mjs
// Runs after prebuild-sdk.mjs, which builds the package it imports.

import console from 'node:console'

import { resolveSiteOrigin } from '../prerender/dist/index.js'

console.log(`site origin: ${resolveSiteOrigin()}`)
