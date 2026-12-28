// Where the browser tests live, named once for the three rules that judge them:
// E2E-LIGHT-DESKTOP, E2E-BOX-MEASURE and E2E-PAGE-GOTO. The walk of textRoots.ts
// does not fit: it reads the whole SDK workspace, and with it the shared toolbox
// that owns the measurement and the navigation those rules send a spec to.
import { existsSync, readdirSync } from 'node:fs'
import { join, relative, sep } from 'node:path'

/** Where the demos live; each one's e2e root is scanned. */
const DEMO_DIRECTORY = 'demo'

/** E2E root inside a demo, appended to that demo's own directory. */
const DEMO_E2E_ROOT = 'tests/e2e'

/** E2E root of the component stands, beside the sources of their pages. */
const STANDS_E2E_ROOT = 'framework/frontend/stands/e2e'

/** Extension of the files the rules read. */
const SOURCE_EXTENSION = '.ts'

/** Never walked: a dependency tree is not this repository's code. */
const SKIPPED_DIRECTORY = 'node_modules'

/**
 * Lists the specs, helpers and configs of every e2e root. A root that is absent
 * is passed over, and no root depends on another being there.
 *
 * @param repositoryRoot Absolute path of the repository root
 * @returns Paths of the TypeScript files below the e2e roots, relative to it, sorted
 */
export function scannedE2eFiles(repositoryRoot: string): string[] {
  const demoDirectory = join(repositoryRoot, DEMO_DIRECTORY)
  const demos = existsSync(demoDirectory)
    ? readdirSync(demoDirectory, { withFileTypes: true })
        .filter((entry) => entry.isDirectory())
        .map((entry) => `${DEMO_DIRECTORY}/${entry.name}/${DEMO_E2E_ROOT}`)
    : []
  const roots = [...demos, STANDS_E2E_ROOT].filter((root) =>
    existsSync(join(repositoryRoot, root)),
  )

  return roots
    .flatMap((root) =>
      typeScriptFiles(join(repositoryRoot, root), repositoryRoot),
    )
    .sort()
}

/**
 * @param directory Absolute path of the directory to walk
 * @param repositoryRoot Absolute path of the repository root, which the paths are made relative to
 * @returns Paths of the TypeScript files below the directory, relative to the repository root
 */
function typeScriptFiles(directory: string, repositoryRoot: string): string[] {
  const files: string[] = []

  for (const entry of readdirSync(directory, { withFileTypes: true })) {
    if (entry.name === SKIPPED_DIRECTORY) {
      continue
    }
    const full = join(directory, entry.name)
    if (entry.isDirectory()) {
      files.push(...typeScriptFiles(full, repositoryRoot))
    } else if (entry.name.endsWith(SOURCE_EXTENSION)) {
      files.push(relative(repositoryRoot, full).split(sep).join('/'))
    }
  }

  return files
}
