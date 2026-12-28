// The e2e roots on a temporary tree of their own. What the real roots hold is
// judged by guard.test.ts, through the three rules that read them.
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'

import { afterEach, beforeEach, expect, it } from 'vitest'

import { scannedE2eFiles } from './e2eRoots.js'

/** A spec, a helper and a config in each of two demos, in path order. */
const DEMO_FILES = [
  'demo/chat/tests/e2e/helpers/screen.ts',
  'demo/chat/tests/e2e/playwright.config.ts',
  'demo/chat/tests/e2e/tests/room.spec.ts',
  'demo/tasks/tests/e2e/helpers/board.ts',
  'demo/tasks/tests/e2e/playwright.config.ts',
  'demo/tasks/tests/e2e/tests/board.spec.ts',
]

/** The same three kinds of file in the stands' root, in path order. */
const STAND_FILES = [
  'framework/frontend/stands/e2e/helpers/stand.ts',
  'framework/frontend/stands/e2e/playwright.config.ts',
  'framework/frontend/stands/e2e/tests/modal.spec.ts',
]

/** Files beside the roots, and files inside them that no rule reads. */
const LEFT_OUT = [
  'demo/chat/frontend/src/screen.ts',
  'demo/chat/tests/e2e/README.md',
  'demo/chat/tests/e2e/node_modules/library/index.ts',
  'demo/chat/tests/e2e/tests/screen.mts',
  'framework/frontend/e2e/geometry.ts',
  'framework/frontend/stands/e2e/node_modules/library/index.ts',
  'framework/frontend/stands/e2e/package.json',
  'framework/frontend/stands/vue/modal.ts',
]

let repositoryRoot: string

beforeEach(() => {
  repositoryRoot = mkdtempSync(join(tmpdir(), 'hilos-e2e-roots-'))
})

afterEach(() => {
  rmSync(repositoryRoot, { recursive: true, force: true })
})

/**
 * Writes the files backwards, so that the order of the list is not the order of
 * their creation.
 *
 * @param paths Paths from the repository root, in path order
 */
function writeFiles(paths: readonly string[]): void {
  for (const path of [...paths].reverse()) {
    const full = join(repositoryRoot, path)
    mkdirSync(dirname(full), { recursive: true })
    writeFileSync(full, '')
  }
}

it('lists the specs, helpers and configs of every demo and of the stands, in path order', () => {
  writeFiles([...DEMO_FILES, ...STAND_FILES, ...LEFT_OUT])

  expect(scannedE2eFiles(repositoryRoot)).toEqual([
    ...DEMO_FILES,
    ...STAND_FILES,
  ])
})

it('reads the stands where there is no demo directory', () => {
  writeFiles(STAND_FILES)

  expect(scannedE2eFiles(repositoryRoot)).toEqual(STAND_FILES)
})

it('reads the demos where there are no stands, and passes over a demo without an e2e root', () => {
  writeFiles(DEMO_FILES)
  mkdirSync(join(repositoryRoot, 'demo/without-e2e'))

  expect(scannedE2eFiles(repositoryRoot)).toEqual(DEMO_FILES)
})

it('lists nothing in an empty repository', () => {
  expect(scannedE2eFiles(repositoryRoot)).toEqual([])
})
