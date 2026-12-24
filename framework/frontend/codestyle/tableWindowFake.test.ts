// TEST-TABLE-WINDOW-FAKE under test against the seeded fixtures, which are the
// only thing proving the checker still fires. The real sources are judged by
// guard.test.ts, which runs every rule of this project against one baseline — a
// rule holding a repository assertion of its own would be a second guard, and
// the baseline is one file.
import {
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

import { expect, it } from 'vitest'

import { checkRepository, checkSource } from './tableWindowFake.js'

/** framework/frontend/codestyle → framework/frontend → framework → the repository. */
const REPOSITORY_ROOT = join(
  dirname(fileURLToPath(import.meta.url)),
  '..',
  '..',
  '..',
)

/** Where the fixtures sit, addressed the way a report line addresses a file. */
const FIXTURES = 'framework/frontend/codestyle/fixtures'

/** The head every report line carries. */
const RULE = 'TEST-TABLE-WINDOW-FAKE'

/** The document every report line ends with. */
const DOC = ' (see docs/agents/frontend/testing-strategy.md)'

/** The tail of a line about a value the rule cannot read. */
const UNREAD =
  ' — this sendTableViewport is written in a form the rule does not read;' +
  ' write a function, vi.fn(), a const of this file holding one, or the' +
  ' sendTableViewport of createTableWindowServer() from @hilos/core/testing' +
  DOC

/** A page test of the SDK, the kind of file the rule is for. */
const PAGE_TEST = 'framework/frontend/react/test/HilosSettingsPage.test.tsx'

/** A fake whose handler answers, one line long. */
const ANSWERING_FAKE =
  'export const fake = { sendTableViewport() { serveWindow() } }\n'

/**
 * @param call The call the handler makes, as the report names it
 * @returns The tail of a line about a handler that does more than record or hand on
 */
function answers(call: string): string {
  return (
    ` — this sendTableViewport calls ${call}; a hand-written one only records` +
    ' the request or hands it to the sendTableViewport of' +
    ' createTableWindowServer() from @hilos/core/testing, which answers with' +
    ` the id of the request${DOC}`
  )
}

/**
 * Runs the checker over a fixture exactly as the repository scan would.
 *
 * @param name File name inside the fixture directory
 * @returns Reported lines, in source order
 */
function reportFixture(name: string): string[] {
  const relativePath = `${FIXTURES}/${name}`

  return checkSource(
    relativePath,
    readFileSync(join(REPOSITORY_ROOT, relativePath), 'utf8'),
  )
}

it('reports exactly the handlers the bad fixture seeds', () => {
  const bad = `${RULE} ${FIXTURES}/badTableWindowFake.ts`

  expect(reportFixture('badTableWindowFake.ts')).toEqual([
    `${bad}:49${answers('serveWindow()')}`,
    `${bad}:58${answers('serveWindow()')}`,
    `${bad}:71${answers('serveWindow()')}`,
    `${bad}:85${answers('serveWindow()')}`,
    `${bad}:101${answers('serveWindow()')}`,
    `${bad}:105${answers('serveWindow()')}`,
    `${bad}:114${answers('a function')}`,
    `${bad}:123${answers('serveWindow()')}`,
    `${bad}:136${answers('serveWindow()')}`,
    `${bad}:141${answers('serveWindow()')}`,
    `${bad}:148${answers('serveWindow()')}`,
    `${bad}:155${answers('serveWindow()')}`,
    `${bad}:157${answers('serveWindow()')}`,
    `${bad}:162${answers('serveWindow()')}`,
    `${bad}:175${answers('serveWindow()')}`,
    `${bad}:181${UNREAD}`,
    `${bad}:190${UNREAD}`,
  ])
})

it('stays silent on the forms the good fixture seeds', () => {
  expect(reportFixture('goodTableWindowFake.ts')).toEqual([])
})

it('lets the connection and the window server answer, and nobody else', () => {
  for (const owner of [
    'framework/frontend/core/src/connection/HilosConnection.ts',
    'framework/frontend/core/src/testing/tableWindowServer.ts',
  ]) {
    expect(checkSource(owner, ANSWERING_FAKE)).toEqual([])
  }
  for (const path of [
    PAGE_TEST,
    'framework/frontend/core/test/testing/tableWindowServer.test.ts',
    'demo/chat/frontend/core/src/testing/tableWindowServer.ts',
  ]) {
    expect(checkSource(path, ANSWERING_FAKE)).toEqual([
      `${RULE} ${path}:1${answers('serveWindow()')}`,
    ])
  }
})

it('names a call made on a member by the member', () => {
  expect(
    checkSource(
      PAGE_TEST,
      'export const fake = {\n' +
        '  sendTableViewport() {\n' +
        '    listeners.forEach((listener) => listener({ data: {} }))\n' +
        '  },\n' +
        '}\n',
    ),
  ).toEqual([`${RULE} ${PAGE_TEST}:2${answers('forEach()')}`])
})

it('reads a member named by a string and a value under its wrappers', () => {
  expect(
    checkSource(
      PAGE_TEST,
      "export const fake = { 'sendTableViewport': ((vi.fn()) satisfies unknown)! }\n",
    ),
  ).toEqual([])
  expect(
    checkSource(
      PAGE_TEST,
      "export const fake = { 'sendTableViewport': ((() => answer()) satisfies unknown)! }\n",
    ),
  ).toEqual([`${RULE} ${PAGE_TEST}:1${answers('answer()')}`])
})

it('does not read a name the file gives no const for', () => {
  for (const declared of [
    "import { handler } from './harness.js'\n",
    'let handler = vi.fn()\n',
    'const { handler } = harness()\n',
    'declare const handler: () => boolean\n',
  ]) {
    expect(
      checkSource(
        PAGE_TEST,
        `${declared}export const fake = { sendTableViewport: handler }\n`,
      ),
    ).toEqual([`${RULE} ${PAGE_TEST}:2${UNREAD}`])
  }
})

it('judges a replacement only where the mock stands for the handler', () => {
  const answering = 'send.mockImplementation(() => answer())\n'

  expect(
    checkSource(
      PAGE_TEST,
      `const send = vi.mocked(wire.sendTableViewport)\n${answering}`,
    ),
  ).toEqual([`${RULE} ${PAGE_TEST}:2${answers('answer()')}`])
  // The same name over another mock, and a mock nobody hands over.
  expect(
    checkSource(
      PAGE_TEST,
      'export function fake(send: Mock) {\n' +
        `  ${answering}` +
        '}\n' +
        'const send = vi.fn()\n' +
        'export const wire = { sendTableViewport: send }\n',
    ),
  ).toEqual([])
  expect(
    checkSource(
      PAGE_TEST,
      `const send = vi.fn()\n${answering}` +
        'export const wire = { sendTableRendered: send, sendTableViewport: vi.fn() }\n',
    ),
  ).toEqual([])
})

it('takes a parameter for the name it hides', () => {
  expect(
    checkSource(
      PAGE_TEST,
      'const handler = vi.fn()\n' +
        'export function fake(handler: unknown) {\n' +
        '  return { sendTableViewport: handler }\n' +
        '}\n',
    ),
  ).toEqual([`${RULE} ${PAGE_TEST}:3${UNREAD}`])
  expect(
    checkSource(
      PAGE_TEST,
      'const handler = vi.fn()\n' +
        'export function fake({ handler }: { handler: unknown }) {\n' +
        '  return { sendTableViewport: handler }\n' +
        '}\n',
    ),
  ).toEqual([`${RULE} ${PAGE_TEST}:3${UNREAD}`])
})

it('ends on consts that name each other', () => {
  expect(
    checkSource(
      PAGE_TEST,
      'const first = second\n' +
        'const second = first\n' +
        'export const fake = { sendTableViewport: first }\n',
    ),
  ).toEqual([`${RULE} ${PAGE_TEST}:3${UNREAD}`])
})

it('walks the SDK workspace and every demo frontend, and nothing beside them', () => {
  const repositoryRoot = mkdtempSync(join(tmpdir(), 'hilos-table-window-fake-'))
  const write = (path: string): void => {
    const full = join(repositoryRoot, path)
    mkdirSync(dirname(full), { recursive: true })
    writeFileSync(full, ANSWERING_FAKE)
  }

  try {
    for (const path of [
      'framework/frontend/vue/src/admin/HilosPage.test.ts',
      'framework/frontend/react/test/HilosPage.test.tsx',
      'framework/frontend/test-support/cases.ts',
      'demo/shop/frontend/test/views/page.test.ts',
      // Not read: the owners, the e2e toolbox, the fixtures, a dependency, a
      // file of another kind, and a demo's e2e suite outside its frontend.
      'framework/frontend/core/src/testing/tableWindowServer.ts',
      'framework/frontend/core/src/connection/HilosConnection.ts',
      'framework/frontend/e2e/tableSignals.ts',
      'framework/frontend/codestyle/fixtures/badTableWindowFake.ts',
      'framework/frontend/react/node_modules/package/index.ts',
      'framework/frontend/react/test/notes.md',
      'demo/shop/tests/e2e/tests/page.spec.ts',
    ]) {
      write(path)
    }

    expect(checkRepository(repositoryRoot)).toEqual(
      [
        'demo/shop/frontend/test/views/page.test.ts',
        'framework/frontend/react/test/HilosPage.test.tsx',
        'framework/frontend/test-support/cases.ts',
        'framework/frontend/vue/src/admin/HilosPage.test.ts',
      ].map((path) => `${RULE} ${path}:1${answers('serveWindow()')}`),
    )
  } finally {
    rmSync(repositoryRoot, { recursive: true, force: true })
  }
})

it('reads a repository that has no demo', () => {
  const repositoryRoot = mkdtempSync(join(tmpdir(), 'hilos-table-window-fake-'))

  try {
    expect(checkRepository(repositoryRoot)).toEqual([])
  } finally {
    rmSync(repositoryRoot, { recursive: true, force: true })
  }
})
