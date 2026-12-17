// WIRE-CONTRACT, its browser half (docs/agents/testing/wire-contracts.md): every
// frame type the browser accepts needs proof on both sides of the wire. The PHP half,
// framework/tests/CodeStyle/Rule/WireContractCoverageRule.php, reads what the
// server declares; what the server sends the browser is declared whole only on
// this side, so this half reads every type the browser accepts and asks of it
// what the PHP half asks of its own contracts.
//
// A frame type is declared in four places, read in this order: a case label of
// the core parser's switch; a key of a signal registry the connection factory
// spreads into projectSchemas; a key of a registry a demo hands the same
// factory; and a type an unknownSignal listener compares the signal's type
// with. Every name is read the way it stands in the source: an identifier of a
// const holding a non-empty string literal, followed through the file's own
// declarations and its relative imports. Sources are read as syntax; no module
// is executed and no type is inferred. Anything else is a line of its own, at
// its place, and a missing anchor is reported on this file, line 1.
//
// The direct guard also checks the conditional browser proof of four outbound
// contracts. The full run checks samples against the declaration readers alone.
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import ts from 'typescript'
import {
  importedValue,
  moduleSource,
  resolveReference,
} from './adminModules.js'
import { LAYERS, unwrap, type Layer } from './adminPages.js'
import { SKIPPED_DIRECTORIES } from './textRoots.js'
import { checkBrowserSurface } from './wireContractBrowserSurface.js'

/** Rule id, shared with the PHP half and listed once in automated-checks.md. */
export const WIRE_CONTRACT_RULE_ID = 'WIRE-CONTRACT'

const DOC = 'docs/agents/testing/wire-contracts.md'

/** This file, from the repository root: where an anchor the tree no longer holds is named. */
const RULE_FILE = 'framework/frontend/codestyle/wireContractCoverage.ts'

/** The rule file as a whole: the anchor that is gone is named in the message. */
const ANCHOR_LINE = 1

/** The sample as a whole: it may not exist yet, so the declaration is named in the message instead. */
const SAMPLE_LINE = 1

/** The core's parse boundary: the case labels of its switch are the frames it reads itself. */
const PARSER_PATH = 'framework/frontend/core/src/protocol/parseSignal.ts'

const PARSER = 'parseSignalValue'

/** The factory of every application connection: the registries it spreads are merged for all of them. */
const FACTORY_PATH =
  'framework/frontend/core/src/connection/createHilosConnection.ts'

const FACTORY = 'createHilosConnection'

/** The class the factory constructs. */
const CONNECTION = 'HilosConnection'

/** The option a registry is merged through, in the factory and in a demo's call of it alike. */
const SCHEMAS = 'projectSchemas'

/** The one function a registry may be built by: it keys its one schema by its argument. */
const PRESETS_REGISTRY = 'settingPresetsSignalSchemas'

/** The connection event a frame no registry knows arrives under. */
const UNKNOWN_SIGNAL = 'unknownSignal'

/** The method a listener subscribes to a connection event through. */
const LISTEN = 'on'

/** The property of a signal its frame type stands in. */
const TYPE = 'type'

const KIND = 'frame'

/**
 * Shared envelopes skipped by the direct frame coverage check. The PHP half
 * checks the named actions and page replies. The rule imports no SDK module.
 */
const OTHER_KINDS = ['action_success', 'action_error', 'page_response']

/** Directory of the framework, which owns every type declared under its frontend. */
const FRAMEWORK = 'framework'

/** Directory holding one subdirectory per demo, each the owner of what its frontend declares. */
const DEMOS = 'demo'

/** The SDK packages, each with its own sources and its own browser tests. */
const PACKAGES = ['core', ...LAYERS]

/** Where an owner keeps its samples, under its own directory. */
const HOME = 'tests/wire-contracts'

/** Where an owner keeps its PHP tests, under its own directory. */
const PHP_TESTS = 'tests'

/** Where a demo declares what its browser accepts, under its own directory. */
const DEMO_SOURCES = 'frontend/src'

/** Where a demo keeps its browser tests, under its own directory. */
const DEMO_BROWSER_TESTS = 'frontend'

/** Who proves a type a core or demo source declares: any browser test of its owner. */
const ANY_BROWSER = 'browser'

/** File name endings that make a PHP file a test — twin of WireContractCoverageRule::TEST_ENDINGS. */
const PHP_TEST_ENDINGS = ['Test.php']

/** File name endings that make a browser file a test — twin of WireContractCoverageRule::TEST_ENDINGS. */
const BROWSER_TEST_ENDINGS = ['.test.ts', '.test.tsx']

/** Sources a browser declaration or a send may stand in. */
const SOURCE_ENDINGS = ['.ts', '.tsx', '.js', '.jsx', '.vue']

/** A file name among the sources that is none: a test of any runner or a type declaration. */
const NOT_SOURCE_NAME = /\.(?:test|spec|e2e)\.|\.d\.ts$/

/** Directories among the sources that hold tests and their data, not sources. */
const NOT_SOURCE_DIRECTORIES = [
  '.git',
  'vendor',
  '__tests__',
  'e2e',
  'fixtures',
  'test',
  'tests',
]

/**
 * Paths that read samples and are no tests of a contract, from the repository
 * root — twin of WireContractCoverageRule::NOT_TESTS. The readers' own tests read
 * a sample out of a temporary home under made-up addresses, and the PHP guard's
 * fixtures — and the test that pins its report over them — name whatever their
 * case needs.
 */
const NOT_TESTS = [
  'framework/tests/CodeStyle/Fixtures',
  'framework/tests/Unit/CodeStyle/WireContractCoverageFixtureTest.php',
  'framework/tests/Unit/WireContractSampleTest.php',
  'framework/frontend/core/test/wireContract/wireContract.test.ts',
]

/** A sample address the way a test hands it to a reader, quoted once — twin of WireContractCoverageRule::NAMED_ADDRESS. */
const NAMED_ADDRESS = /'((?:action|page|frame)\/[^'/\\]+\.json)'/g

/** A place in the tree, its path from the root. */
interface Site {
  path: string
  line: number
}

/** A frame type as one declaration names it. */
interface Declaration extends Site {
  type: string
  by: string
}

interface Finding extends Site {
  message: string
}

/** One contract: its owner, its sample, the declaration it is reported by and who must prove it in the browser. */
interface Contract {
  owner: string
  sample: string
  first: Declaration
  provers: Set<string>
}

/** The addresses an owner's tests name: its PHP tests, and its browser tests by who they prove for. */
interface NamedAddresses {
  php: Set<string>
  browser: Map<string, Set<string>>
}

/** What one run has read so far. */
interface Reading {
  root: string
  declarations: Declaration[]
  findings: Finding[]
  sources: Map<string, ts.SourceFile>
  registries: Set<string>
}

/** A const declaration, the file it stands in, its name and its value. */
interface ConstDeclaration {
  file: ts.SourceFile
  name: string
  declaration: ts.VariableDeclaration
  initializer: ts.Expression
}

/**
 * The browser half of WIRE-CONTRACT over a repository or a fixture tree laid
 * out as one.
 *
 * @param root Absolute root of a repository or fixture tree.
 * @returns Finished report lines in path, line and message order.
 */
export function checkTree(root: string): string[] {
  const { reading, contracts, sources } = readDeclarations(root)
  const requiringProof = contracts.filter(
    ({ first }) => !OTHER_KINDS.includes(first.type),
  )
  const named = new Map<string, NamedAddresses>()
  const proofsFor = (owner: string): NamedAddresses => {
    let proofs = named.get(owner)
    if (!proofs) {
      proofs = namedAddresses(root, owner)
      named.set(owner, proofs)
    }
    return proofs
  }
  for (const contract of requiringProof) {
    judge(reading, contract, proofsFor(contract.owner))
  }
  reading.findings.push(
    ...checkBrowserSurface(
      root,
      sources,
      (owner) => proofsFor(owner).browser.get(ANY_BROWSER)!,
      { framework: FRAMEWORK, home: HOME },
    ),
  )
  return describeFindings(reading.findings)
}

/**
 * @param root Absolute root of a repository or fixture tree.
 * @returns Declared sample paths, including shared envelopes, and declaration findings.
 */
export function readDeclaredSamples(root: string): {
  addresses: string[]
  findings: string[]
} {
  const { reading, contracts } = readDeclarations(root)
  return {
    addresses: contracts.map(({ sample }) => sample),
    findings: describeFindings(reading.findings),
  }
}

/** Read the same declarations for evidence coverage and for sample existence. */
function readDeclarations(root: string): {
  reading: Reading
  contracts: Contract[]
  sources: string[]
} {
  const reading: Reading = {
    root,
    declarations: [],
    findings: [],
    sources: new Map(),
    registries: new Set(),
  }
  readParser(reading)
  readFactory(reading)
  const sources = declaringSources(root)
  const texts = new Map(
    sources.map((path) => [path, readFileSync(join(root, path), 'utf8')]),
  )
  for (const path of sources) {
    if (path.startsWith(`${DEMOS}/`) && texts.get(path)?.includes(FACTORY))
      readDemoConnections(reading, path)
  }
  for (const path of sources) {
    if (texts.get(path)?.includes(UNKNOWN_SIGNAL)) readListeners(reading, path)
  }
  return { reading, contracts: readContracts(reading), sources }
}

function describeFindings(findings: Finding[]): string[] {
  return findings
    .sort(
      (a, b) =>
        compareText(a.path, b.path) ||
        a.line - b.line ||
        compareText(a.message, b.message),
    )
    .map(
      (finding) =>
        `${WIRE_CONTRACT_RULE_ID} ${finding.path}:${finding.line} — ${finding.message} (see ${DOC})`,
    )
}

/**
 * @param repositoryRoot Absolute repository root.
 * @returns Every uncovered frame contract and every unreadable declaration of the repository.
 */
export function checkRepository(repositoryRoot: string): string[] {
  return checkTree(repositoryRoot)
}

/** Read the case labels of the core parser's switch. */
function readParser(reading: Reading): void {
  const silence = 'the frame types the core parser reads itself'
  const file = sourceOf(reading, PARSER_PATH)
  const parser = file && topLevelFunction(file, PARSER)
  if (!file || !parser?.body) {
    missingAnchor(
      reading,
      `${PARSER} is not declared in ${PARSER_PATH}`,
      silence,
    )
    return
  }
  const choice = parser.body.statements.find(ts.isSwitchStatement)
  if (!choice) {
    missingAnchor(reading, `${PARSER} has no switch`, silence)
    return
  }
  const labels = choice.caseBlock.clauses.filter(ts.isCaseClause)
  if (labels.length === 0) {
    missingAnchor(reading, `the switch of ${PARSER} has no case label`, silence)
    return
  }
  for (const label of labels) {
    readName(
      reading,
      file,
      label.expression,
      PARSER,
      `a case label of ${PARSER}`,
    )
  }
}

/** Read the registries the connection factory spreads into the connection's projectSchemas. */
function readFactory(reading: Reading): void {
  const silence = 'the frame types of the registries every connection merges'
  const file = sourceOf(reading, FACTORY_PATH)
  const factory = file && topLevelFunction(file, FACTORY)
  if (!file || !factory?.body) {
    missingAnchor(
      reading,
      `${FACTORY} is not declared in ${FACTORY_PATH}`,
      silence,
    )
    return
  }
  const construction = descendants(factory.body).find(
    (node): node is ts.NewExpression =>
      ts.isNewExpression(node) &&
      ts.isIdentifier(node.expression) &&
      node.expression.text === CONNECTION,
  )
  if (!construction) {
    missingAnchor(reading, `${FACTORY} constructs no ${CONNECTION}`, silence)
    return
  }
  const options = construction.arguments?.[0]
  const schemas = options && propertyNamed(unwrap(options), SCHEMAS)
  if (!schemas) {
    missingAnchor(
      reading,
      `new ${CONNECTION} in ${FACTORY} is given no ${SCHEMAS}`,
      silence,
    )
    return
  }
  // The project's own registries arrive through the factory's options and are
  // read where a demo hands them over, not here.
  const slot = factory.parameters[0]?.name
  readSpreads(
    reading,
    file,
    schemas,
    `new ${CONNECTION} in ${FACTORY}`,
    (spread) =>
      slot !== undefined &&
      ts.isIdentifier(slot) &&
      ts.isPropertyAccessExpression(spread) &&
      spread.name.text === SCHEMAS &&
      ts.isIdentifier(spread.expression) &&
      spread.expression.text === slot.text,
  )
}

/**
 * Read the registries a demo hands the connection factory; a call without
 * projectSchemas declares no type of the demo's own.
 */
function readDemoConnections(reading: Reading, path: string): void {
  const file = sourceOf(reading, path)!
  for (const node of descendants(file)) {
    if (
      !ts.isCallExpression(node) ||
      !ts.isIdentifier(node.expression) ||
      node.expression.text !== FACTORY ||
      node.arguments.length === 0
    )
      continue
    const options = unwrap(node.arguments[0])
    if (!ts.isObjectLiteralExpression(options)) {
      refuse(
        reading,
        file,
        node.arguments[0],
        `the options of ${FACTORY} are not an object literal (${excerpt(file, options)}):` +
          ` the guard reads the project's registries only from ${SCHEMAS}: { ...REGISTRY }`,
      )
      continue
    }
    const schemas = propertyNamed(options, SCHEMAS)
    if (schemas) readSpreads(reading, file, schemas, FACTORY, () => false)
  }
}

/** Read the types each unknownSignal listener of the file compares the signal's type with. */
function readListeners(reading: Reading, path: string): void {
  const file = sourceOf(reading, path)!
  const by = `an ${UNKNOWN_SIGNAL} listener`
  for (const node of descendants(file)) {
    if (
      !ts.isCallExpression(node) ||
      !ts.isPropertyAccessExpression(node.expression) ||
      node.expression.name.text !== LISTEN ||
      node.arguments.length < 2 ||
      !ts.isStringLiteral(node.arguments[0]) ||
      node.arguments[0].text !== UNKNOWN_SIGNAL
    )
      continue
    const handler = unwrap(node.arguments[1])
    const parameter =
      (ts.isArrowFunction(handler) || ts.isFunctionExpression(handler)) &&
      handler.parameters.length === 1
        ? handler.parameters[0].name
        : undefined
    if (!parameter || !ts.isIdentifier(parameter)) {
      refuse(
        reading,
        file,
        node,
        `${by} is not an inline function of one named parameter (${excerpt(file, handler)}):` +
          ` the guard reads the frame types it accepts only from <parameter>.${TYPE} === CONSTANT`,
      )
      continue
    }
    const signalType = `${parameter.text}.${TYPE}`
    let compared = false
    for (const inner of descendants(handler)) {
      if (
        !ts.isBinaryExpression(inner) ||
        (inner.operatorToken.kind !== ts.SyntaxKind.EqualsEqualsEqualsToken &&
          inner.operatorToken.kind !==
            ts.SyntaxKind.ExclamationEqualsEqualsToken)
      )
        continue
      const sides = [inner.left, inner.right]
      const typeSide = sides.findIndex(
        (side) =>
          ts.isPropertyAccessExpression(side) &&
          side.name.text === TYPE &&
          ts.isIdentifier(side.expression) &&
          side.expression.text === parameter.text,
      )
      if (typeSide === -1) continue
      compared = true
      readName(
        reading,
        file,
        sides[1 - typeSide],
        by,
        `the type ${by} compares ${signalType} with`,
      )
    }
    if (!compared) {
      refuse(
        reading,
        file,
        node,
        `${by} never compares ${signalType} with a constant:` +
          ' the guard cannot read the frame types it accepts',
      )
    }
  }
}

/**
 * Read the entries of a projectSchemas object: each spreads a registry, or is
 * the slot the factory leaves for the project.
 */
function readSpreads(
  reading: Reading,
  file: ts.SourceFile,
  schemas: ts.ObjectLiteralElementLike,
  where: string,
  isSlot: (spread: ts.Expression) => boolean,
): void {
  const value = ts.isPropertyAssignment(schemas)
    ? unwrap(schemas.initializer)
    : undefined
  if (!value || !ts.isObjectLiteralExpression(value)) {
    refuse(
      reading,
      file,
      schemas,
      `the ${SCHEMAS} of ${where} are not an object literal (${excerpt(file, schemas)}):` +
        ' the guard reads registries only from { ...REGISTRY }',
    )
    return
  }
  for (const element of value.properties) {
    if (ts.isSpreadAssignment(element)) {
      const spread = unwrap(element.expression)
      if (ts.isIdentifier(spread)) {
        readRegistry(reading, file, spread)
        continue
      }
      if (isSlot(spread)) continue
    }
    refuse(
      reading,
      file,
      element,
      `the ${SCHEMAS} of ${where} hold an entry that is not a spread registry (${excerpt(file, element)}):` +
        ' the guard reads registries only from { ...REGISTRY }',
    )
  }
}

/** Read the keys of one registry, once per run whoever spreads it. */
function readRegistry(
  reading: Reading,
  file: ts.SourceFile,
  spread: ts.Identifier,
): void {
  const target = constDeclaration(reading, file, spread.text)
  if (!target) {
    refuse(
      reading,
      file,
      spread,
      `the registry ${spread.text} does not resolve to a const of the tree:` +
        ' the guard reads a registry only from its declaration, through relative imports',
    )
    return
  }
  const { name } = target
  const key = `${target.file.fileName}:${name}`
  if (reading.registries.has(key)) return
  reading.registries.add(key)

  const value = unwrap(target.initializer)
  if (ts.isObjectLiteralExpression(value)) {
    for (const property of value.properties) {
      if (
        ts.isPropertyAssignment(property) &&
        ts.isComputedPropertyName(property.name)
      ) {
        readName(
          reading,
          target.file,
          property.name.expression,
          name,
          `a key of ${name}`,
        )
        continue
      }
      refuse(
        reading,
        target.file,
        property,
        `${name} has an entry not keyed by [CONSTANT] (${excerpt(target.file, property)}):` +
          ' the guard reads a frame type only from a computed key naming a const',
      )
    }
    return
  }
  if (
    ts.isCallExpression(value) &&
    ts.isIdentifier(value.expression) &&
    value.expression.text === PRESETS_REGISTRY &&
    value.arguments.length === 1
  ) {
    readName(
      reading,
      target.file,
      value.arguments[0],
      name,
      `the argument of ${PRESETS_REGISTRY} in ${name}`,
    )
    return
  }
  refuse(
    reading,
    target.file,
    target.declaration,
    `${name} is neither an object literal keyed by constants nor ${PRESETS_REGISTRY}(CONSTANT)` +
      ` (${excerpt(target.file, value)}): the guard cannot read its frame types`,
  )
}

/**
 * Read one name on the wire: an identifier of a const holding a non-empty
 * string literal declares a type, anything else is a line at its place.
 */
function readName(
  reading: Reading,
  file: ts.SourceFile,
  expression: ts.Expression,
  by: string,
  what: string,
): void {
  const name = unwrap(expression)
  if (!ts.isIdentifier(name)) {
    refuse(
      reading,
      file,
      expression,
      `${what} is not a constant (${excerpt(file, expression)}):` +
        ' the guard reads a frame type only from an identifier of a const holding a string literal',
    )
    return
  }
  const type = stringConstant(reading, file, name.text, new Set())
  if (type === undefined) {
    refuse(
      reading,
      file,
      expression,
      `${what} (${name.text}) does not resolve to a const holding a non-empty string literal:` +
        ' the frame type cannot be read',
    )
    return
  }
  reading.declarations.push({ type, by, ...site(file, expression) })
}

/** Gather the declarations into one contract per sample, the first declaration naming it. */
function readContracts(reading: Reading): Contract[] {
  const contracts = new Map<string, Contract>()
  for (const declaration of reading.declarations) {
    const owner = ownerOf(declaration.path)
    if (owner === undefined) {
      reading.findings.push({
        ...declaration,
        message:
          `${declaration.by} declares ${KIND} '${declaration.type}' outside ${FRAMEWORK}/frontend` +
          ` and ${DEMOS}/<name>/frontend: no owner has a home for its sample`,
      })
      continue
    }
    const sample = `${owner}/${HOME}/${KIND}/${declaration.type}.json`
    const contract = contracts.get(sample) ?? {
      owner,
      sample,
      first: declaration,
      provers: new Set<string>(),
    }
    contract.provers.add(layerOf(declaration.path) ?? ANY_BROWSER)
    contracts.set(sample, contract)
  }
  return [...contracts.values()]
}

/** Report everything one contract lacks, or nothing when it is covered. */
function judge(
  reading: Reading,
  contract: Contract,
  named: NamedAddresses,
): void {
  const { type, by, path, line } = contract.first
  const address = `${KIND}/${type}.json`
  const missing: string[] = []
  if (!isFile(join(reading.root, contract.sample)))
    missing.push('no sample file')
  if (!named.php.has(address)) missing.push(`no PHP test names '${address}'`)
  for (const prover of [ANY_BROWSER, ...LAYERS]) {
    if (
      contract.provers.has(prover) &&
      !named.browser.get(prover)?.has(address)
    )
      missing.push(`no ${prover} test names '${address}'`)
  }
  if (missing.length === 0) return
  reading.findings.push({
    path: contract.sample,
    line: SAMPLE_LINE,
    message:
      `${KIND} '${type}' accepted by ${by} at ${path}:${line}` +
      ` is not covered: ${missing.join('; ')}`,
  })
}

/**
 * Read the tests of one owner once. A type the core or a demo declares is
 * proven by any browser test of its owner; one a view package declares, only
 * by a test of that package.
 */
function namedAddresses(root: string, owner: string): NamedAddresses {
  const php = addressesNamedUnder(
    root,
    `${owner}/${PHP_TESTS}`,
    PHP_TEST_ENDINGS,
  )
  if (owner !== FRAMEWORK) {
    return {
      php,
      browser: new Map([
        [
          ANY_BROWSER,
          addressesNamedUnder(
            root,
            `${owner}/${DEMO_BROWSER_TESTS}`,
            BROWSER_TEST_ENDINGS,
          ),
        ],
      ]),
    }
  }
  const browser = new Map(
    PACKAGES.map((name) => [
      name,
      addressesNamedUnder(
        root,
        `${FRAMEWORK}/frontend/${name}`,
        BROWSER_TEST_ENDINGS,
      ),
    ]),
  )
  browser.set(
    ANY_BROWSER,
    new Set([...browser.values()].flatMap((addresses) => [...addresses])),
  )
  return { php, browser }
}

/** The addresses the tests under one directory name, the excluded ones left out. */
function addressesNamedUnder(
  root: string,
  directory: string,
  endings: string[],
): Set<string> {
  const named = new Set<string>()
  const tests = filesUnder(
    root,
    directory,
    (path) =>
      endings.some((ending) => path.endsWith(ending)) &&
      !NOT_TESTS.includes(path),
  )
  for (const path of tests) {
    for (const match of readFileSync(join(root, path), 'utf8').matchAll(
      NAMED_ADDRESS,
    ))
      named.add(match[1])
  }
  return named
}

/** All demo owners, including those without a frontend or any declarations. */
function demoOwners(root: string): string[] {
  return isDirectory(join(root, DEMOS))
    ? readdirSync(join(root, DEMOS), { withFileTypes: true })
        .filter((entry) => entry.isDirectory())
        .map((entry) => `${DEMOS}/${entry.name}`)
    : []
}

/**
 * Every browser source of the SDK packages and the demo frontends, sorted:
 * what this half reads declarations in and the browser surface reads sends in.
 */
function declaringSources(root: string): string[] {
  return [
    ...PACKAGES.map((name) => `${FRAMEWORK}/frontend/${name}/src`),
    ...demoOwners(root).map((owner) => `${owner}/${DEMO_SOURCES}`),
  ]
    .flatMap((directory) =>
      filesUnder(root, directory, (path) =>
        isBrowserSource(path.slice(directory.length + 1)),
      ),
    )
    .sort(compareText)
}

/** A file by its path inside a source directory: no test, no test data, no type declaration. */
function isBrowserSource(path: string): boolean {
  const directories = path.split('/')
  const name = directories.pop()!
  return (
    SOURCE_ENDINGS.some((ending) => name.endsWith(ending)) &&
    !NOT_SOURCE_NAME.test(name) &&
    !directories.some((directory) => NOT_SOURCE_DIRECTORIES.includes(directory))
  )
}

/**
 * Walk one directory of the tree. Dependencies and build output are pruned by
 * name before the walk descends — a demo frontend's node_modules alone holds
 * tens of thousands of files — and an excluded directory by its path.
 */
function filesUnder(
  root: string,
  directory: string,
  keep: (path: string) => boolean,
): string[] {
  if (!isDirectory(join(root, directory))) return []
  const found: string[] = []
  for (const entry of readdirSync(join(root, directory), {
    withFileTypes: true,
  })) {
    const path = `${directory}/${entry.name}`
    if (entry.isDirectory()) {
      if (
        !SKIPPED_DIRECTORIES.includes(entry.name) &&
        !NOT_TESTS.includes(path)
      )
        found.push(...filesUnder(root, path, keep))
    } else if (entry.isFile() && keep(path)) {
      found.push(path)
    }
  }
  return found
}

/**
 * The const a name stands for in a file: declared at its top level, or
 * imported through a relative path. Anything else is not followed.
 */
function constDeclaration(
  reading: Reading,
  file: ts.SourceFile,
  name: string,
): ConstDeclaration | undefined {
  for (const statement of file.statements) {
    if (!ts.isVariableStatement(statement)) continue
    const declaration = statement.declarationList.declarations.find(
      (item) => ts.isIdentifier(item.name) && item.name.text === name,
    )
    if (declaration) return asConst(file, declaration)
  }
  const imported = importedValue(file, name)
  const target =
    imported && resolveReference(reading.root, file.fileName, imported)
  if (!target?.node || !ts.isVariableDeclaration(target.node)) return undefined
  return asConst(target.node.getSourceFile(), target.node)
}

/** The declaration as a const of its file, or nothing when it is not one. */
function asConst(
  file: ts.SourceFile,
  declaration: ts.VariableDeclaration,
): ConstDeclaration | undefined {
  const { initializer } = declaration
  if (
    !initializer ||
    !ts.isIdentifier(declaration.name) ||
    (ts.getCombinedNodeFlags(declaration) & ts.NodeFlags.Const) === 0
  )
    return undefined
  return { file, name: declaration.name.text, declaration, initializer }
}

/** The non-empty string a const holds, followed through consts it is set to. */
function stringConstant(
  reading: Reading,
  file: ts.SourceFile,
  name: string,
  seen: Set<string>,
): string | undefined {
  const key = `${file.fileName}:${name}`
  if (seen.has(key)) return undefined
  const target = constDeclaration(reading, file, name)
  if (!target) return undefined
  const value = unwrap(target.initializer)
  if (ts.isStringLiteral(value))
    return value.text === '' ? undefined : value.text
  if (ts.isIdentifier(value))
    return stringConstant(
      reading,
      target.file,
      value.text,
      new Set([...seen, key]),
    )
  return undefined
}

/** A file of the tree, parsed once per run; nothing when it is not there. */
function sourceOf(reading: Reading, path: string): ts.SourceFile | undefined {
  const cached = reading.sources.get(path)
  if (cached) return cached
  if (!isFile(join(reading.root, path))) return undefined
  const file = moduleSource(reading.root, path)
  reading.sources.set(path, file)
  return file
}

function topLevelFunction(
  file: ts.SourceFile,
  name: string,
): ts.FunctionDeclaration | undefined {
  return file.statements.find(
    (statement): statement is ts.FunctionDeclaration =>
      ts.isFunctionDeclaration(statement) && statement.name?.text === name,
  )
}

/** The property of an object literal under a plain name, of any form. */
function propertyNamed(
  expression: ts.Expression,
  name: string,
): ts.ObjectLiteralElementLike | undefined {
  if (!ts.isObjectLiteralExpression(expression)) return undefined
  return expression.properties.find(
    (property) =>
      property.name !== undefined &&
      (ts.isIdentifier(property.name) || ts.isStringLiteral(property.name)) &&
      property.name.text === name,
  )
}

/** Every node below one, in source order. */
function descendants(node: ts.Node): ts.Node[] {
  const found: ts.Node[] = []
  const visit = (child: ts.Node): void => {
    found.push(child)
    ts.forEachChild(child, visit)
  }
  ts.forEachChild(node, visit)
  return found
}

/** The owner of a declaring file: the framework, a demo, or nobody. */
function ownerOf(path: string): string | undefined {
  if (path.startsWith(`${FRAMEWORK}/frontend/`)) return FRAMEWORK
  const demo = new RegExp(`^${DEMOS}/([^/]+)/frontend/`).exec(path)
  return demo ? `${DEMOS}/${demo[1]}` : undefined
}

/** The view package a declaring file belongs to, or nothing for the core and the demos. */
function layerOf(path: string): Layer | undefined {
  return LAYERS.find((layer) =>
    path.startsWith(`${FRAMEWORK}/frontend/${layer}/src/`),
  )
}

function site(file: ts.SourceFile, node: ts.Node): Site {
  return {
    path: file.fileName,
    line: file.getLineAndCharacterOfPosition(node.getStart(file)).line + 1,
  }
}

/** The source text of a node on one line, as a report line quotes it. */
function excerpt(file: ts.SourceFile, node: ts.Node): string {
  return node.getText(file).replace(/\s+/g, ' ')
}

function refuse(
  reading: Reading,
  file: ts.SourceFile,
  node: ts.Node,
  message: string,
): void {
  reading.findings.push({ ...site(file, node), message })
}

/** The anchor has no place in the tree any more, so the line stands on this file. */
function missingAnchor(reading: Reading, gone: string, silence: string): void {
  reading.findings.push({
    path: RULE_FILE,
    line: ANCHOR_LINE,
    message: `${gone}: ${silence} go unread — follow the anchor to its new name, or restore it`,
  })
}

function isFile(path: string): boolean {
  return statSync(path, { throwIfNoEntry: false })?.isFile() === true
}

function isDirectory(path: string): boolean {
  return statSync(path, { throwIfNoEntry: false })?.isDirectory() === true
}

/** Order by UTF-16 code units, the way the PHP half compares its lines. */
function compareText(left: string, right: string): number {
  return left < right ? -1 : left > right ? 1 : 0
}
