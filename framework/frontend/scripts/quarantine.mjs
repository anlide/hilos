import { relative } from 'node:path'

export const QUARANTINE_TAG_PREFIX = '@quarantine:'
export const QUARANTINE_LINE_PREFIX = 'hilos-quarantine: '
const FLAKE_PATTERN = /^@quarantine:(F-[0-9]{3,})$/
const STATUSES = new Set([
  'passed',
  'failed',
  'timedOut',
  'skipped',
  'interrupted',
  'notRun',
])

/** Read static tags, including the inherited tags exposed by TestCase.tags. */
export function quarantineFlake(tags) {
  const flakes = new Set()
  for (const tag of tags) {
    if (!tag.includes(QUARANTINE_TAG_PREFIX)) continue
    const match = FLAKE_PATTERN.exec(tag)
    if (!match) throw new Error(`Malformed quarantine tag: ${tag}`)
    flakes.add(match[1])
  }
  if (flakes.size > 1) {
    throw new Error(`Conflicting quarantine tags: ${[...flakes].join(', ')}`)
  }
  return [...flakes][0] ?? null
}

/**
 * Convert one public Playwright TestCase into the version-1 plan row. The file is
 * the spec that loads the test, not a shared registrar outside the test
 * directory that declares it. Only such a test carries a source: the file where
 * its test() call stands, which its line belongs to.
 */
export function plannedTest(test, rootDir) {
  const titlePath = [test.title]
  let fileSuite = null
  for (let suite = test.parent; suite; suite = suite.parent) {
    if (suite.type === 'describe' && suite.title) titlePath.unshift(suite.title)
    if (suite.type === 'file') fileSuite ??= suite
  }
  const fromRoot = (path) => relative(rootDir, path).replaceAll('\\', '/')
  const file = fromRoot(fileSuite?.location?.file ?? test.location.file)
  const source = fromRoot(test.location.file)
  const row = {
    project: test.parent.project()?.name ?? '',
    file,
    ...(source === file ? {} : { source }),
    line: test.location.line,
    titlePath,
    flake: quarantineFlake(test.tags),
  }
  return { ...row, selector: testSelector(row) }
}

/** A token the native list line would split at a separator or trim. */
function breaksTestList(token) {
  return /[\r\n›]/u.test(token) || token.trim() !== token
}

/** Fully qualified native --test-list entry; no regular expressions involved. */
export function testSelector(test) {
  const tokens = [test.project, test.file, ...test.titlePath]
  if (
    tokens.some(breaksTestList) ||
    !test.titlePath.length ||
    test.titlePath.some((title) => !title)
  ) {
    throw new Error(
      'Test identity cannot be represented by a Playwright test list',
    )
  }
  return `[${test.project}] › ${test.file}:${test.line} › ${test.titlePath.join(' › ')}`
}

/**
 * The native --test-list lines that select one plan row. Playwright loads a spec
 * whose path a line names and selects a test whose test() call stands in the
 * file a line names, so a test with a source takes two lines: the selector loads
 * the spec, and the same identity with the source in place of the file selects
 * the test.
 */
export function testListLines(test) {
  if (!Object.hasOwn(test, 'source')) return [test.selector]
  return [test.selector, testSelector({ ...test, file: test.source })]
}

/** Split the selected collection, retaining its native report order. */
export function partitionTests(tests) {
  return {
    main: tests.filter((test) => test.flake === null),
    quarantine: tests.filter((test) => test.flake !== null),
  }
}

/** Line numbers locate a declaration; they never identify an observation. */
export function quarantineIdentity(test) {
  return JSON.stringify([test.flake, test.project, test.file, test.titlePath])
}

/**
 * Compare the tests a run collected with its plan rows, counting a repeated
 * identity as often as it occurs. Line and flake take no part in the match.
 *
 * @param {Array<object>} planned Plan rows the run was asked to execute.
 * @param {Array<object>} observed Plan rows of the tests the run collected.
 * @returns {{ missing: Array<object>, unexpected: Array<object> }}
 */
export function diffPlannedTests(planned, observed) {
  const identity = (test) =>
    JSON.stringify([test.project, test.file, test.titlePath])
  const remaining = new Map()
  for (const test of observed) {
    const rows = remaining.get(identity(test)) ?? []
    rows.push(test)
    remaining.set(identity(test), rows)
  }
  const missing = []
  for (const test of planned) {
    const rows = remaining.get(identity(test))
    if (rows?.length) rows.shift()
    else missing.push(test)
  }
  return { missing, unexpected: [...remaining.values()].flat() }
}

/**
 * Complete one run's observations against its plan, publishing each identity once.
 * A host failure may demote a browser pass; it never hides a test's own failure.
 *
 * @param {Array<object>} tests Selected plan rows.
 * @param {Array<object>} observations Actual reporter observations.
 * @param {{ reason?: string, hostError?: string }} options Missing/host reasons.
 */
export function normalizeResults(tests, observations, options = {}) {
  const observed = new Map()
  for (const observation of observations) {
    if (!STATUSES.has(observation.status)) {
      throw new Error(`Unknown quarantine status: ${observation.status}`)
    }
    const key = quarantineIdentity(observation)
    if (observed.has(key)) throw new Error('Duplicate quarantine observation')
    observed.set(key, observation)
  }
  const emitted = new Set()
  return tests.flatMap((test) => {
    if (test.flake === null) return []
    const key = quarantineIdentity(test)
    if (emitted.has(key)) return []
    emitted.add(key)
    const observation = observed.get(key)
    let status = observation?.status ?? 'notRun'
    let reason =
      observation?.reason ??
      options.reason ??
      options.hostError ??
      'No test result was reported'
    if (status === 'passed' && options.hostError) {
      status = 'failed'
      reason = options.hostError
    }
    return [
      {
        flake: test.flake,
        status,
        file: test.file,
        line: test.line,
        project: test.project,
        titlePath: test.titlePath,
        reason,
      },
    ]
  })
}

/** The public one-line protocol consumed by the repository runner and host. */
export function quarantineLine(observation) {
  return QUARANTINE_LINE_PREFIX + JSON.stringify(observation)
}

/** Refuse a missing or incompatible sidecar instead of broadening selection. */
export function readPlan(value) {
  if (value?.version !== 1 || !Array.isArray(value.tests)) {
    throw new Error('Invalid quarantine plan version or tests')
  }
  for (const test of value.tests) {
    if (
      typeof test.project !== 'string' ||
      typeof test.file !== 'string' ||
      !test.file ||
      (Object.hasOwn(test, 'source') &&
        (typeof test.source !== 'string' ||
          !test.source ||
          breaksTestList(test.source) ||
          test.source === test.file)) ||
      !Number.isInteger(test.line) ||
      test.line < 1 ||
      !Array.isArray(test.titlePath) ||
      test.titlePath.some((title) => typeof title !== 'string') ||
      (test.flake !== null && !/^F-[0-9]{3,}$/.test(test.flake)) ||
      test.selector !== testSelector(test)
    )
      throw new Error('Invalid quarantine plan test')
  }
  return value.tests
}
