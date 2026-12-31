// Build the component stands: every page of stands/<vue|react|angular> into
// stands/dist, a catalog that links them into stands/dist/index.html, and the
// list of what was built into stands/dist/pages.json.
//
// Usage: node build-component-stands.mjs
//
// The SDK is not built here. The pages consume its dist, so a stale or incomplete
// one is refused by name: building it silently would hide which code the pages
// were made from. The view layers build one after another and independently — a
// broken one does not cost the verdict on the others. The catalog is written once
// every page is built, and pages.json last, so a missing list means there is no
// build.

import { spawnSync } from 'node:child_process'
import console from 'node:console'
import { createRequire } from 'node:module'
import { delimiter, dirname, join } from 'node:path'
import process from 'node:process'
import { fileURLToPath } from 'node:url'

import {
  STAND_SDKS,
  catalogHtml,
  clearDirectory,
  readStands,
  unbuiltPages,
  writeCatalog,
  writePageList,
} from './componentStands.mjs'
import { sdkDistStale } from './staleness.mjs'

/** The SDK workspace root — resolved from this file, so callers pass no paths. */
const workspaceDir = dirname(dirname(fileURLToPath(import.meta.url)))
const standsDir = join(workspaceDir, 'stands')
const distDir = join(standsDir, 'dist')

/** The SDK packages the pages are built from. */
const SDK_PACKAGES = ['core', 'vue', 'react', 'angular']

/**
 * The tools' search path: the stands' own installs before the workspace's, since
 * the two carry different majors of Vite.
 */
const toolPath = [
  join(standsDir, 'node_modules', '.bin'),
  join(workspaceDir, 'node_modules', '.bin'),
  process.env.PATH,
].join(delimiter)

/**
 * End the command with the reasons it cannot finish.
 *
 * @param {string[]} reasons One line each.
 * @returns {never}
 */
function refuse(reasons) {
  for (const reason of reasons) console.error(`stands: ${reason}`)
  process.exit(1)
}

/**
 * Run one tool with its output let through.
 *
 * @param {string} command The executable.
 * @param {string[]} args Its arguments.
 * @param {string} cwd The directory to run in.
 * @returns {boolean} Whether it succeeded.
 */
function run(command, args, cwd) {
  const result = spawnSync(command, args, {
    cwd,
    stdio: 'inherit',
    env: { ...process.env, PATH: toolPath },
  })
  if (result.error)
    console.error(`stands: cannot run ${command}: ${result.error.message}`)
  return result.status === 0
}

/**
 * Build the pages of one view layer. Vite checks no types, so the type check
 * runs before it; the Angular compiler checks its own, one page per build.
 *
 * @param {string} sdk The view layer.
 * @param {string[]} components Its pages.
 * @returns {string[]} The names of the builds that failed.
 */
function build(sdk, components) {
  const sdkDir = join(standsDir, sdk)
  if (sdk === 'angular') {
    return components
      .filter(
        (component) =>
          !run('ng', ['build', '--configuration', component], sdkDir),
      )
      .map((component) => `${sdk}/${component}`)
  }
  const built =
    run(sdk === 'vue' ? 'vue-tsc' : 'tsc', ['--noEmit'], sdkDir) &&
    run('vite', ['build'], sdkDir)
  return built ? [] : [sdk]
}

const stale = SDK_PACKAGES.map((name) => ({
  name,
  ...sdkDistStale(join(workspaceDir, name)),
})).filter((verdict) => verdict.stale)
if (stale.length > 0) {
  refuse([
    ...stale.map(
      ({ name, reason }) => `the build of @hilos/${name} is stale — ${reason}`,
    ),
    'build the SDK first: composer run test:framework:frontend:build',
  ])
}

const { pages, refusals } = readStands(standsDir)
if (refusals.length > 0) refuse(refusals)

clearDirectory(distDir)

const failed = []
for (const sdk of STAND_SDKS) {
  const components = pages
    .filter((page) => page.sdk === sdk)
    .map((page) => page.component)
  if (components.length === 0) {
    console.log(`stands: ${sdk} has no pages — skipped`)
    continue
  }
  console.log(`stands: building ${sdk} — ${components.join(', ')}`)
  failed.push(...build(sdk, components))
}
if (failed.length > 0) refuse([`the build failed: ${failed.join(', ')}`])

const themeHead = join(workspaceDir, 'core', 'bin', 'theme-head.mjs')
if (!run(process.execPath, [themeHead, distDir], workspaceDir))
  refuse(['the first-frame theme pass failed'])

const unbuilt = unbuiltPages(distDir, pages)
if (unbuilt.length > 0) {
  refuse(
    unbuilt.map(
      ({ sdk, component }) =>
        `${sdk}/${component}: the build left no index.html`,
    ),
  )
}

// Loaded here, not at the top: without a built SDK the import would fail before
// the stale SDK is refused by name.
const { insertThemeHeadScript } =
  await import('../core/dist/theme/themeHeadScript.js')
// The stands' own dependency, wherever the workspace install put it.
const stylesheet = createRequire(join(standsDir, 'package.json')).resolve(
  'bootstrap/dist/css/bootstrap.min.css',
)
writeCatalog(distDir, insertThemeHeadScript(catalogHtml(pages)), stylesheet)

writePageList(distDir, pages)
console.log(`stands: built ${pages.map((page) => page.path).join(' ')}`)
