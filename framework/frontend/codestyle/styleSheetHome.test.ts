// STYLE-SHEET-HOME under test against the seeded fixture trees, which are the
// only thing proving the checker still fires. The real SDK and demo frontends are
// judged by guard.test.ts, which runs every rule of this project against one
// baseline.
//
// The fixtures are trees rather than files because this rule judges a file list:
// a stylesheet is legal by its path and by nothing else, so the case has to have
// a sanctioned home of its own to be a case at all.
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

import { expect, it } from 'vitest'

import { checkRepository, checkTree } from './styleSheetHome.js'

/** framework/frontend/codestyle → framework/frontend → framework → the repository. */
const REPOSITORY_ROOT = join(
  dirname(fileURLToPath(import.meta.url)),
  '..',
  '..',
  '..',
)

/** Where the two fixture trees sit, relative to the repository root. */
const FIXTURES = 'framework/frontend/codestyle/fixtures/styleSheetHome'

/**
 * The sanctioned home of the fixture trees, addressed from the tree being judged.
 * The good tree carries the file, the bad one does not — which is the point: the
 * same list decides both times.
 */
const FIXTURE_SANCTIONED = ['hilos-styles.scss']

/** The tail every report line carries, kept in one place so a test reads short. */
const CURE =
  ' custom declarations live only in hilos-styles.scss' +
  ' (see docs/agents/frontend/styling-rules.md)'

/**
 * Runs the checker over one fixture tree, which addresses its files from its own
 * root the way the repository scan addresses them from the repository's.
 *
 * @param name Directory name inside the fixture directory
 * @returns Reported lines, in path order
 */
function reportFixture(name: string): string[] {
  return checkTree(join(REPOSITORY_ROOT, FIXTURES, name), FIXTURE_SANCTIONED)
}

it('reports exactly the homes the bad fixture tree seeds', () => {
  expect(reportFixture('bad')).toEqual([
    `STYLE-SHEET-HOME Widget.ts:11 — a component declares styles of its own;${CURE}`,
    `STYLE-SHEET-HOME Widget.ts:12 — a component declares styles of its own;${CURE}`,
    `STYLE-SHEET-HOME Widget.vue:7 — an SFC carries a <style> block;${CURE}`,
    `STYLE-SHEET-HOME app.css:1 — a stylesheet outside the Bootstrap Sass layer;${CURE}`,
  ])
})

it('stays silent on the look-alikes the good fixture tree seeds', () => {
  expect(reportFixture('good')).toEqual([])
})

it('allows the generated Bootstrap stylesheet and reports a stylesheet beside it', () => {
  const root = mkdtempSync(join(tmpdir(), 'hilos-style-sheet-'))
  try {
    const source = 'framework/frontend/vue/src'
    mkdirSync(join(root, source), { recursive: true })
    writeFileSync(join(root, source, 'bootstrap.bidi.min.css'), '')
    writeFileSync(join(root, source, 'other.css'), '')

    expect(checkRepository(root)).toEqual([
      `STYLE-SHEET-HOME ${source}/other.css:1 — a stylesheet outside the Bootstrap Sass layer;${CURE}`,
    ])
  } finally {
    rmSync(root, { recursive: true, force: true })
  }
})

it('reports escaped component and style property names', () => {
  const root = mkdtempSync(join(tmpdir(), 'hilos-style-sheet-'))
  try {
    writeFileSync(
      join(root, 'Widget.ts'),
      String.raw`@Comp\u006fnent({
  st\u0079les: ['p { color: red }'],
  st\u0079leUrls: ['./widget.css'],
})
export class Widget {}`,
    )
    expect(checkTree(root, [])).toEqual([
      `STYLE-SHEET-HOME Widget.ts:2 — a component declares styles of its own;${CURE}`,
      `STYLE-SHEET-HOME Widget.ts:3 — a component declares styles of its own;${CURE}`,
    ])
  } finally {
    rmSync(root, { recursive: true, force: true })
  }
})

it('reports a stylesheet the sanctioned list does not name, whatever it is called', () => {
  expect(checkTree(join(REPOSITORY_ROOT, FIXTURES, 'good'), [])).toEqual([
    `STYLE-SHEET-HOME hilos-styles.scss:1 — a stylesheet outside the Bootstrap Sass layer;${CURE}`,
  ])
})
