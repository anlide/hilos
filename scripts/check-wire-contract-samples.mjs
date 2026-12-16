import { readdirSync, readFileSync, statSync } from 'node:fs'
import { createRequire } from 'node:module'
import { join } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const DOC = 'docs/agents/testing/wire-contracts.md'
const KINDS = ['action', 'page', 'frame']
const SAMPLE_ADDRESS =
  /^(?:framework|demo\/[^/\\]+)\/tests\/wire-contracts\/(?:action|page|frame)\/[^/\\]+\.json$/u

/**
 * @param {string} root Root both declaration readers scanned.
 * @param {unknown} php Addresses from the PHP reader.
 * @param {unknown} browser Addresses from the TypeScript reader.
 * @returns {string[]} Findings at sample paths absent from both declarations.
 */
export function checkSampleAddresses(root, php, browser) {
  const live = new Set([
    ...requireAddresses(php, 'PHP'),
    ...requireAddresses(browser, 'TypeScript'),
  ])
  const demos = directoryEntries(join(root, 'demo'))
    .filter((entry) => entry.isDirectory())
    .map((entry) => `demo/${entry.name}`)

  const orphaned = []
  for (const owner of ['framework', ...demos]) {
    for (const kind of KINDS) {
      const directory = `${owner}/tests/wire-contracts/${kind}`
      for (const entry of directoryEntries(join(root, directory))) {
        if (!entry.isFile() || !entry.name.endsWith('.json')) continue
        const address = `${directory}/${entry.name}`
        if (!live.has(address)) orphaned.push(address)
      }
    }
  }
  return orphaned
    .sort()
    .map(
      (address) =>
        `WIRE-CONTRACT ${address}:1 — sample has no live wire declaration at this address (see ${DOC})`,
    )
}

function directoryEntries(path) {
  if (statSync(path, { throwIfNoEntry: false }) === undefined) return []
  return readdirSync(path, { withFileTypes: true })
}

function requireAddresses(addresses, reader) {
  if (
    !Array.isArray(addresses) ||
    addresses.length === 0 ||
    addresses.some(
      (address) => typeof address !== 'string' || !SAMPLE_ADDRESS.test(address),
    )
  ) {
    throw new Error(`${reader} reader returned no valid sample address list`)
  }
  return addresses
}

function readPhpAddresses() {
  try {
    return requireAddresses(JSON.parse(readFileSync(0, 'utf8')), 'PHP')
  } catch (error) {
    throw new Error(`cannot read PHP declarations from stdin: ${error.message}`)
  }
}

async function readBrowserDeclarations(root) {
  const frontend = fileURLToPath(
    new URL('../framework/frontend/', import.meta.url),
  )
  try {
    const frontendRequire = createRequire(join(frontend, 'package.json'))
    const { runnerImport } = await import(
      pathToFileURL(frontendRequire.resolve('vite')).href
    )
    const { module } = await runnerImport(
      join(frontend, 'codestyle/wireContractCoverage.ts'),
      { root: frontend },
    )
    const reading = module.readDeclaredSamples(root)
    if (!Array.isArray(reading?.findings)) {
      throw new Error('reader returned no declaration report')
    }
    return reading
  } catch (error) {
    throw new Error(`cannot read TypeScript declarations: ${error.message}`)
  }
}

if (import.meta.main) {
  const root = process.argv[2] ?? fileURLToPath(new URL('..', import.meta.url))
  try {
    const php = readPhpAddresses()
    const browser = await readBrowserDeclarations(root)
    const findings = browser.findings.length
      ? browser.findings
      : checkSampleAddresses(root, php, browser.addresses)
    for (const finding of findings) console.error(finding)
    if (findings.length) process.exitCode = 1
  } catch (error) {
    console.error(`WIRE-CONTRACT ${root}: ${error.message}`)
    process.exitCode = 1
  }
}
