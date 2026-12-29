// The flaky-line rule on synthetic Playwright results: which outcomes are counted,
// how a name is spelled, and — the whole point of the gate — that a clean run
// prints nothing at all. No browser and no run are involved, which is exactly why
// the rule takes the reported tests as an argument.
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { expect, it, vi } from 'vitest'

import UnstableReporter, { unstableLine } from './unstable-reporter.mjs'

/** The config root every fake test below is addressed relative to. */
const ROOT_DIR = '/work/tests/e2e'

/** A Playwright `TestCase`, as much of one as the rule reads. */
function testCase(outcome: string, file: string, line: number) {
  return { outcome: () => outcome, location: { file: ROOT_DIR + file, line } }
}

/** A test that failed and then passed on a retry — the thing being counted. */
const FLAKY = testCase('flaky', '/tests/chat.spec.ts', 42)

/** A second one, in another spec, so a list has something to join. */
const ALSO_FLAKY = testCase('flaky', '/tests/table.spec.ts', 7)

/** A test that passed the first time, which is what most of a run looks like. */
const EXPECTED = testCase('expected', '/tests/chat.spec.ts', 12)

/** A shared registrar declares the same test for two different specs. */
const SHARED_FLAKY = ['vue', 'react'].map((project) => ({
  ...FLAKY,
  location: { file: join(ROOT_DIR, '../../e2e/shared.ts'), line: 42 },
  parent: {
    location: { file: join(ROOT_DIR, `${project}.spec.ts`), line: 0 },
    project: () => ({ name: project }),
  },
}))

it('says nothing when no test flickered', () => {
  expect(unstableLine([EXPECTED], ROOT_DIR)).toBeNull()
})

it('says nothing when the run had no tests at all', () => {
  expect(unstableLine([], ROOT_DIR)).toBeNull()
})

it('names the one test that flickered, relative to the config root', () => {
  expect(unstableLine([EXPECTED, FLAKY], ROOT_DIR)).toBe(
    'hilos-unstable: 1 (tests/chat.spec.ts:42)',
  )
})

it('counts and lists every test that flickered', () => {
  expect(unstableLine([FLAKY, EXPECTED, ALSO_FLAKY], ROOT_DIR)).toBe(
    'hilos-unstable: 2 (tests/chat.spec.ts:42, tests/table.spec.ts:7)',
  )
})

it('counts neither a failure nor a skip as a flicker', () => {
  const graded = [
    testCase('unexpected', '/tests/chat.spec.ts', 20),
    testCase('skipped', '/tests/chat.spec.ts', 30),
  ]

  expect(unstableLine(graded, ROOT_DIR)).toBeNull()
})

it('writes the line to stdout once the run ends', () => {
  const written = reportedBy([EXPECTED, FLAKY])

  expect(written).toEqual(['hilos-unstable: 1 (tests/chat.spec.ts:42)\n'])
})

it('writes NOTHING at all when the run was clean', () => {
  expect(reportedBy([EXPECTED])).toEqual([])
})

it('names both projects at the shared declaration when enabled', () => {
  expect(reportedBy(SHARED_FLAKY, { includeProject: true })).toEqual([
    'hilos-unstable: 2 ([vue] ../../e2e/shared.ts:42, [react] ../../e2e/shared.ts:42)\n',
  ])
})

it('keeps the previous line by default for tests with projects', () => {
  expect(reportedBy(SHARED_FLAKY)).toEqual([
    'hilos-unstable: 2 (../../e2e/shared.ts:42, ../../e2e/shared.ts:42)\n',
  ])
})

it('collects actual quarantine attempts silently, preserving partial results', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hilos-results-unit-'))
  const file = join(directory, 'results.json')
  vi.stubEnv('HILOS_E2E_PHASE', 'quarantine')
  vi.stubEnv('HILOS_E2E_RESULT_FILE', file)
  const stdout = vi.spyOn(process.stdout, 'write').mockReturnValue(true)
  const reporter = new UnstableReporter()
  const tagged = {
    ...FLAKY,
    title: 'tagged',
    tags: ['@quarantine:F-023'],
    parent: {
      type: 'file',
      title: 'file',
      parent: null,
      project: () => ({ name: 'desktop' }),
    },
  }
  try {
    reporter.onBegin({ rootDir: ROOT_DIR }, { allTests: () => [tagged] })
    expect(JSON.parse(readFileSync(file, 'utf8'))).toEqual({
      version: 1,
      tests: [],
    })
    reporter.onTestEnd(tagged, {
      status: 'timedOut',
      error: { message: 'test cap' },
    })
    const result = JSON.parse(readFileSync(file, 'utf8'))
    expect(result.tests).toEqual([
      {
        flake: 'F-023',
        status: 'timedOut',
        file: 'tests/chat.spec.ts',
        line: 42,
        project: 'desktop',
        titlePath: ['tagged'],
        reason: 'test cap',
      },
    ])
    reporter.onEnd()
    expect(stdout).not.toHaveBeenCalled()
    expect(JSON.parse(readFileSync(file, 'utf8'))).toEqual(result)
  } finally {
    stdout.mockRestore()
    vi.unstubAllEnvs()
    rmSync(directory, { recursive: true, force: true })
  }
})

it('writes a quarantine reason without the color codes Playwright adds', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hilos-results-unit-'))
  const file = join(directory, 'results.json')
  vi.stubEnv('HILOS_E2E_PHASE', 'quarantine')
  vi.stubEnv('HILOS_E2E_RESULT_FILE', file)
  const reporter = new UnstableReporter()
  const tagged = {
    ...FLAKY,
    title: 'tagged',
    tags: ['@quarantine:F-023'],
    parent: {
      type: 'file',
      title: 'file',
      parent: null,
      project: () => ({ name: 'desktop' }),
    },
  }
  try {
    reporter.onBegin({ rootDir: ROOT_DIR }, { allTests: () => [tagged] })
    reporter.onTestEnd(tagged, {
      status: 'timedOut',
      error: {
        message: '\u001b[31mTest timeout of 90000ms exceeded.\u001b[39m',
      },
    })
    const [written] = JSON.parse(readFileSync(file, 'utf8')).tests
    expect(written.reason).toBe('Test timeout of 90000ms exceeded.')
  } finally {
    vi.unstubAllEnvs()
    rmSync(directory, { recursive: true, force: true })
  }
})

it('records the tests main collected for the runner, silently and only in main', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hilos-observed-unit-'))
  const file = join(directory, 'main-observed.json')
  vi.stubEnv('HILOS_E2E_MAIN_OBSERVED_FILE', file)
  const collected = {
    ...EXPECTED,
    title: 'collected',
    tags: [],
    parent: {
      type: 'file',
      title: 'chat.spec.ts',
      location: { file: ROOT_DIR + '/tests/chat.spec.ts', line: 0 },
      parent: null,
      project: () => ({ name: 'desktop' }),
    },
  }
  try {
    vi.stubEnv('HILOS_E2E_PHASE', 'diagnostic')
    expect(reportedBy([collected])).toEqual([])
    expect(existsSync(file)).toBe(false)
    vi.stubEnv('HILOS_E2E_PHASE', 'main')
    expect(reportedBy([collected])).toEqual([])
    expect(JSON.parse(readFileSync(file, 'utf8'))).toEqual({
      version: 1,
      tests: [
        {
          project: 'desktop',
          file: 'tests/chat.spec.ts',
          line: 12,
          titlePath: ['collected'],
          flake: null,
          selector: '[desktop] › tests/chat.spec.ts:12 › collected',
        },
      ],
    })
  } finally {
    vi.unstubAllEnvs()
    rmSync(directory, { recursive: true, force: true })
  }
})

it('retains ordinary unstable reporting for tagged diagnostic repetitions', () => {
  vi.stubEnv('HILOS_E2E_PHASE', 'diagnostic')
  try {
    expect(reportedBy([{ ...FLAKY, tags: ['@quarantine:F-023'] }])).toEqual([
      'hilos-unstable: 1 (tests/chat.spec.ts:42)\n',
    ])
  } finally {
    vi.unstubAllEnvs()
  }
})

/**
 * Everything the reporter writes to stdout over a whole run of the given tests.
 *
 * @param tests What the fake suite reports.
 * @param options Reporter options passed by Playwright.
 * @returns The chunks written, so that "wrote nothing" is an empty array rather
 *   than an absent assertion.
 */
function reportedBy(
  tests: ReturnType<typeof testCase>[],
  options?: ConstructorParameters<typeof UnstableReporter>[0],
): string[] {
  const written: string[] = []
  const stdout = vi
    .spyOn(process.stdout, 'write')
    .mockImplementation((chunk: string | Uint8Array): boolean => {
      written.push(String(chunk))

      return true
    })
  try {
    const reporter = new UnstableReporter(options)
    reporter.onBegin({ rootDir: ROOT_DIR }, { allTests: () => tests })
    reporter.onEnd()
  } finally {
    stdout.mockRestore()
  }

  return written
}
