// What the component stands command decides: which pages exist, whether they can
// be built at all, what a finished build owes, and the list it leaves behind.
//
// A stand page is a folder stands/<vue|react|angular>/<component>/ holding an
// index.html; the folder's name is the name in its address, /<sdk>/<component>/.
//
// Everything here is filesystem-only — no spawning — so the rules are testable
// against a real tmp dir and build-component-stands.mjs stays thin: the pairing
// staleness.mjs and npm-install-if-stale.mjs already use in this folder.

import {
  existsSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { join } from 'node:path'

/** The view layers a stand page can belong to, in the order they build and list. */
export const STAND_SDKS = ['vue', 'react', 'angular']

/** Folders a view layer's directory may hold beside its pages; dot-folders are never pages either. */
const SERVICE_FOLDERS = ['node_modules', 'dist']

/** The one project of stands/angular/angular.json, whose build configurations are the pages. */
const ANGULAR_PROJECT = 'component-stands'

/**
 * One stand page.
 *
 * @typedef {{ sdk: string, component: string, path: string }} StandPage
 */

/**
 * The folders of one view layer that are pages or were meant to be, by name.
 *
 * @param {string} sdkDir The view layer's directory, stands/<sdk>.
 * @returns {string[]} The folder names, sorted.
 */
function pageFolders(sdkDir) {
  return readdirSync(sdkDir, { withFileTypes: true })
    .filter(
      (entry) =>
        entry.isDirectory() &&
        !entry.name.startsWith('.') &&
        !SERVICE_FOLDERS.includes(entry.name),
    )
    .map((entry) => entry.name)
    .sort()
}

/**
 * The page names stands/angular/angular.json can build.
 *
 * @param {string} angularDir The Angular stands directory.
 * @returns {string[]} The build configuration names.
 */
function angularConfigurations(angularDir) {
  const workspace = JSON.parse(
    readFileSync(join(angularDir, 'angular.json'), 'utf8'),
  )
  return Object.keys(
    workspace.projects[ANGULAR_PROJECT].architect.build.configurations,
  )
}

/**
 * The pages of all three view layers and every reason not to build them.
 *
 * A folder without an index.html is a refusal rather than a skip: the build
 * would otherwise come out green with that page missing from the list.
 *
 * @param {string} standsDir The stands directory.
 * @returns {{ pages: StandPage[], refusals: string[] }} The pages in list order,
 *   and one line per refusal naming its page.
 */
export function readStands(standsDir) {
  const pages = []
  const refusals = []
  for (const sdk of STAND_SDKS) {
    const folders = pageFolders(join(standsDir, sdk))
    for (const component of folders) {
      if (existsSync(join(standsDir, sdk, component, 'index.html'))) {
        pages.push({ sdk, component, path: `/${sdk}/${component}/` })
      } else {
        refusals.push(`${sdk}/${component}: the folder has no index.html`)
      }
    }
    if (sdk !== 'angular') continue
    const configurations = angularConfigurations(join(standsDir, sdk))
    for (const component of folders) {
      if (!configurations.includes(component))
        refusals.push(
          `${sdk}/${component}: stands/angular/angular.json has no build configuration for this folder`,
        )
    }
    for (const component of configurations) {
      if (!folders.includes(component))
        refusals.push(
          `${sdk}/${component}: stands/angular/angular.json has a build configuration, but there is no such folder`,
        )
    }
  }
  if (pages.length === 0 && refusals.length === 0) {
    refusals.push(
      `there are no stand pages: no <component>/index.html under ${STAND_SDKS.map((sdk) => `stands/${sdk}`).join(', ')}`,
    )
  }
  return { pages, refusals }
}

/**
 * The entries of one Vite build: every page of its view layer by name.
 *
 * @param {string} sdkDir The view layer's directory, stands/<sdk>.
 * @returns {Record<string, string>} Each page's index.html, keyed by component.
 */
export function standEntries(sdkDir) {
  return Object.fromEntries(
    pageFolders(sdkDir).map((component) => [
      component,
      join(sdkDir, component, 'index.html'),
    ]),
  )
}

/**
 * Empty a directory and keep the directory itself. No view layer's build clears
 * all of stands/dist, so this is what removes a deleted page from the output.
 *
 * @param {string} dir The directory; created when it is absent.
 * @returns {void}
 */
export function clearDirectory(dir) {
  mkdirSync(dir, { recursive: true })
  for (const entry of readdirSync(dir)) {
    rmSync(join(dir, entry), { recursive: true, force: true })
  }
}

/**
 * The pages a finished build did not produce.
 *
 * @param {string} distDir The build output directory.
 * @param {StandPage[]} pages The pages that were to be built.
 * @returns {StandPage[]} Those without a built index.html.
 */
export function unbuiltPages(distDir, pages) {
  return pages.filter(
    ({ sdk, component }) =>
      !existsSync(join(distDir, sdk, component, 'index.html')),
  )
}

/**
 * Write the list of built pages. Its presence is the proof of a finished build,
 * so it is written last and only after every page is there.
 *
 * @param {string} distDir The build output directory.
 * @param {StandPage[]} pages The built pages, in list order.
 * @returns {void}
 */
export function writePageList(distDir, pages) {
  writeFileSync(join(distDir, 'pages.json'), `${JSON.stringify({ pages })}\n`)
}
