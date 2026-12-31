// What the component stands command decides: which pages exist, whether they can
// be built at all, what a finished build owes, and the catalog and the list it
// leaves behind.
//
// A stand page is a folder stands/<vue|react|angular>/<component>/ holding an
// index.html; the folder's name is the name in its address, /<sdk>/<component>/.
//
// Everything here is filesystem-only — no spawning — so the rules are testable
// against a real tmp dir and build-component-stands.mjs stays thin: the pairing
// staleness.mjs and npm-install-if-stale.mjs already use in this folder.

import {
  copyFileSync,
  existsSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs'
import { dirname, join } from 'node:path'

/** The view layers a stand page can belong to, in the order they build and list. */
export const STAND_SDKS = /** @type {const} */ (['vue', 'react', 'angular'])

/** Folders a view layer's directory may hold beside its pages; dot-folders are never pages either. */
const SERVICE_FOLDERS = ['node_modules', 'dist']

/** The one project of stands/angular/angular.json, whose build configurations are the pages. */
const ANGULAR_PROJECT = 'component-stands'

/** The page list left by the stands build. */
const PAGE_LIST_FILE = 'pages.json'

/** The view layers' names as the catalog writes them. */
const SDK_NAMES = { vue: 'Vue', react: 'React', angular: 'Angular' }

/**
 * The catalog's stylesheet under dist. No page writes there: a view layer's
 * build keeps its own files under dist/<sdk>.
 */
const CATALOG_STYLESHEET = 'assets/bootstrap.min.css'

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
      !statSync(join(distDir, sdk, component, 'index.html'), {
        throwIfNoEntry: false,
      })?.isFile(),
  )
}

/**
 * The catalog of the built pages: a row per component, by name, and a column per
 * view layer. A pair without a page gets a dash.
 *
 * @param {StandPage[]} pages The built pages.
 * @returns {string} The HTML, before the first-frame theme script.
 */
export function catalogHtml(pages) {
  const components = [...new Set(pages.map((page) => page.component))].sort()
  const cell = (component, sdk) => {
    const page = pages.find(
      (page) => page.sdk === sdk && page.component === component,
    )
    return page
      ? `<a data-id="stand-${sdk}-${component}" href="${page.path}">${SDK_NAMES[sdk]}</a>`
      : '—'
  }
  const rows = components.map(
    (component) => `          <tr>
            <th scope="row">${component}</th>
${STAND_SDKS.map((sdk) => `            <td>${cell(component, sdk)}</td>`).join('\n')}
          </tr>`,
  )
  return `<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Component stands</title>
    <link rel="stylesheet" href="/${CATALOG_STYLESHEET}" />
  </head>
  <body>
    <main class="container py-4" data-id="component-stands-catalog">
      <h1>Component stands</h1>
      <table class="table">
        <thead>
          <tr>
            <th scope="col">Component</th>
${STAND_SDKS.map((sdk) => `            <th scope="col">${SDK_NAMES[sdk]}</th>`).join('\n')}
          </tr>
        </thead>
        <tbody>
${rows.join('\n')}
        </tbody>
      </table>
    </main>
  </body>
</html>
`
}

/**
 * Write the catalog at the root of the output, with the stylesheet it links.
 *
 * @param {string} distDir The build output directory.
 * @param {string} html The catalog page.
 * @param {string} stylesheet The Bootstrap stylesheet to copy.
 * @returns {void}
 */
export function writeCatalog(distDir, html, stylesheet) {
  const target = join(distDir, CATALOG_STYLESHEET)
  mkdirSync(dirname(target), { recursive: true })
  copyFileSync(stylesheet, target)
  writeFileSync(join(distDir, 'index.html'), html)
}

/**
 * Write the list last, after checking every built page. A later build can fail
 * before clearing this output.
 *
 * @param {string} distDir The build output directory.
 * @param {StandPage[]} pages The built pages, in list order.
 * @returns {void}
 */
export function writePageList(distDir, pages) {
  writeFileSync(join(distDir, PAGE_LIST_FILE), `${JSON.stringify({ pages })}\n`)
}

/**
 * Read the built page list in order and verify every listed index.html.
 *
 * @param {string} distDir The build output directory.
 * @returns {StandPage[]} The validated pages.
 */
export function readBuiltStands(distDir) {
  const listPath = join(distDir, PAGE_LIST_FILE)
  let list
  try {
    list = JSON.parse(readFileSync(listPath, 'utf8'))
  } catch (error) {
    throw new Error(
      `Cannot read built stand list ${listPath}: ${error.message}`,
      {
        cause: error,
      },
    )
  }

  const pages = list?.pages
  if (!Array.isArray(pages) || pages.length === 0) {
    throw new Error(`${listPath}: expected a nonempty pages array`)
  }

  const paths = new Set()
  for (const [index, page] of pages.entries()) {
    const { sdk, component, path } = page ?? {}
    if (!STAND_SDKS.includes(sdk)) {
      throw new Error(`${listPath}: page ${index + 1} has an unknown SDK`)
    }
    if (
      typeof component !== 'string' ||
      component.trim() === '' ||
      component.includes('/') ||
      component === '.' ||
      component === '..'
    ) {
      throw new Error(
        `${listPath}: page ${index + 1} has an invalid component name`,
      )
    }
    const expectedPath = `/${sdk}/${component}/`
    if (path !== expectedPath) {
      throw new Error(`${listPath}: expected page path ${expectedPath}`)
    }
    if (paths.has(path)) {
      throw new Error(`${listPath}: duplicate page ${path}`)
    }
    paths.add(path)
  }

  const unbuilt = unbuiltPages(distDir, pages)
  if (unbuilt.length > 0) {
    const indexes = unbuilt.map(({ path }) => `${path}index.html`)
    throw new Error(`${listPath}: missing built files ${indexes.join(', ')}`)
  }
  return pages
}
