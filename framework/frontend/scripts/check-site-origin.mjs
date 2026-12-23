// The last `prebuild` check of a project that prerenders with a Vite SSR build:
// refuse a missing or malformed HILOS_ORIGINS before `vite build` empties
// `dist`. The prerender step reads the same address, but only after the client
// build has already replaced the served files.
//
// Usage: node check-site-origin.mjs
// Runs after prebuild-sdk.mjs, which builds the package it imports.

import console from 'node:console'

import { resolveSiteOrigin } from '../prerender/dist/index.js'

console.log(`site origin: ${resolveSiteOrigin()}`)
