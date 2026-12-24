// TEST-TABLE-WINDOW-FAKE, the machine half of the window-server rule in
// docs/agents/frontend/testing-strategy.md ("Shared behavior across view
// frameworks"): a test answers a table's window request only through
// `createTableWindowServer` from `@hilos/core/testing`.
//
// A table asks for its window through `sendTableViewport` and waits for the
// answer that carries the id of that request. A local fake that answered from
// inside its own `sendTableViewport` handed the rows back without the id, or
// with one copied by hand; the request stayed open, and after the skeleton
// delay the rows gave way to loading. Under load such a test failed, and the
// failure read as a missing element rather than as the open request it was.
//
// What is judged is the request handler, not a name in the file. A window a
// test sends by itself is the same text whether the page asked for it or not,
// and what a page asks cannot be read off a source. So the rule reads every
// value a file gives a `sendTableViewport`, and that value may do two things
// only: record the request, or hand it to the `sendTableViewport` of another
// connection, which is how the window server takes it. A function that replaces
// what a mock does later is such a value too, once the mock is known to stand
// for a `sendTableViewport`. The forms it reads are a closed set, the ones the
// tests are written in; a value in any other form is reported as unread rather
// than guessed at.
//
// The rule has no PHP half: the fakes it governs are TypeScript only.
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { join, relative, sep } from 'node:path'

import ts from 'typescript'

import { SKIPPED_DIRECTORIES } from './textRoots.js'

/** Rule id, listed once in automated-checks.md. */
export const TEST_TABLE_WINDOW_FAKE_RULE_ID = 'TEST-TABLE-WINDOW-FAKE'

/** The document that owns the rule; every report line ends with it. */
const DOC = 'docs/agents/frontend/testing-strategy.md'

/** The connection member a table sends its window request through. */
const REQUEST_METHOD = 'sendTableViewport'

/**
 * The two files that own an answering `sendTableViewport`: the connection
 * itself and the window server.
 */
const OWNERS = [
  'framework/frontend/core/src/connection/HilosConnection.ts',
  'framework/frontend/core/src/testing/tableWindowServer.ts',
]

/** The SDK workspace, walked whole: sources, tests and their shared helpers. */
const FRAMEWORK_ROOT = 'framework/frontend'

/** Where the demos live; each one's frontend is walked. */
const DEMO_DIRECTORY = 'demo'

/** The frontend inside a demo, appended to that demo's own directory. */
const DEMO_FRONTEND = 'frontend'

/**
 * Left out by exact path: the e2e toolbox drives a real server and holds no
 * fake connection, and the checkers' fixtures are broken on purpose.
 */
const EXCLUDED_PATHS = [
  'framework/frontend/e2e',
  'framework/frontend/codestyle/fixtures',
]

/** Extensions of the files this checker reads. */
const SOURCE_EXTENSIONS = ['.ts', '.tsx']

/** Member calls a request handler may make: record the request, or hand it on. */
const ALLOWED_MEMBER_CALLS = ['push', REQUEST_METHOD]

/** The vitest object whose mocks the rule reads. */
const VITEST_OBJECT = 'vi'

/** `vi.fn`, a mock that answers nothing unless it is handed a function. */
const MOCK_FACTORY = 'fn'

/** `vi.spyOn`, which wraps a member written elsewhere. */
const SPY_FACTORY = 'spyOn'

/** `vi.mocked`, which types a member written elsewhere as the mock it is. */
const MOCK_CAST = 'mocked'

/** Mock methods that replace what a mock does with the function they are handed. */
const MOCK_REPLACEMENTS = ['mockImplementation', 'mockImplementationOnce']

/** Mock methods that make a mock answer the call with a value and do nothing. */
const MOCK_CONSTANTS = ['mockReturnValue', 'mockReturnValueOnce']

/** Every mock method the rule reads. */
const MOCK_METHODS = [...MOCK_REPLACEMENTS, ...MOCK_CONSTANTS]

/** What a handler that does more than record or hand on is told, after the call it makes. */
const ANSWERS =
  '; a hand-written one only records the request or hands it to the' +
  ` ${REQUEST_METHOD} of createTableWindowServer() from @hilos/core/testing,` +
  ' which answers with the id of the request'

/** What a value the rule cannot read is told. */
const UNREAD =
  ` — this ${REQUEST_METHOD} is written in a form the rule does not read;` +
  ' write a function, vi.fn(), a const of this file holding one, or the' +
  ` ${REQUEST_METHOD} of createTableWindowServer() from @hilos/core/testing`

/**
 * Reports every `sendTableViewport` this file writes that answers the request
 * itself or is written in a form the rule does not read, in source order.
 *
 * @param relativePath Path of the file from the repository root, as it appears in the report
 * @param source Contents of the file
 * @returns One finished report line per offending site
 */
export function checkSource(relativePath: string, source: string): string[] {
  if (OWNERS.includes(relativePath) || !source.includes(REQUEST_METHOD)) {
    return []
  }

  const sourceFile = ts.createSourceFile(
    relativePath,
    source,
    ts.ScriptTarget.Latest,
    true,
  )
  const findings: { position: number; tail: string }[] = []
  // The consts whose value a file hands to a `sendTableViewport`.
  const handlers = new Set<ts.Node>()

  const report = (node: ts.Node, value: ts.Node): void => {
    const tail = judge(value, handlers, new Set())
    if (tail !== null) {
      findings.push({ position: node.getStart(sourceFile), tail })
    }
  }
  const replacements: ts.CallExpression[] = []
  const visit = (node: ts.Node): void => {
    const value = writtenHandler(node)
    if (value !== null) {
      report(node, value)
    }
    if (
      ts.isCallExpression(node) &&
      mockUnder(node, MOCK_REPLACEMENTS) !== null
    ) {
      replacements.push(node)
    }
    ts.forEachChild(node, visit)
  }
  visit(sourceFile)

  // A mock is often replaced a line before it is handed over, so what a name
  // stands for is known only once the whole file has been read.
  for (const replacement of replacements) {
    const replaced = replacement.arguments[0]
    if (
      replaced !== undefined &&
      standsForRequest(mockOf(replacement), handlers)
    ) {
      report(replacement, replaced)
    }
  }

  return findings
    .sort((left, right) => left.position - right.position)
    .map(({ position, tail }) => {
      const line = sourceFile.getLineAndCharacterOfPosition(position).line + 1

      return `${TEST_TABLE_WINDOW_FAKE_RULE_ID} ${relativePath}:${line}${tail} (see ${DOC})`
    })
}

/**
 * Reports every offending `sendTableViewport` in the SDK workspace and the
 * demos' frontends, in path order.
 *
 * @param repositoryRoot Absolute path of the repository root
 * @returns One finished report line per offending site
 */
export function checkRepository(repositoryRoot: string): string[] {
  return scannedRoots(repositoryRoot)
    .flatMap((root) => sourceFiles(join(repositoryRoot, root), repositoryRoot))
    .sort()
    .flatMap((file) =>
      checkSource(file, readFileSync(join(repositoryRoot, file), 'utf8')),
    )
}

/**
 * The value a node gives a `sendTableViewport`, when the node is one of the
 * places a file writes one: a member of an object literal or of a class, or an
 * assignment to a member.
 *
 * @param node Any node of the file
 * @returns The written value, or null when the node writes none
 */
function writtenHandler(node: ts.Node): ts.Node | null {
  if (ts.isPropertyAssignment(node) && isRequestMethod(node.name)) {
    return node.initializer
  }
  if (ts.isShorthandPropertyAssignment(node) && isRequestMethod(node.name)) {
    return node.name
  }
  if (ts.isMethodDeclaration(node) && isRequestMethod(node.name)) {
    return node
  }
  if (ts.isPropertyDeclaration(node) && isRequestMethod(node.name)) {
    return node.initializer ?? null
  }
  if (
    ts.isBinaryExpression(node) &&
    node.operatorToken.kind === ts.SyntaxKind.EqualsToken &&
    isRequestMember(node.left)
  ) {
    return node.right
  }

  return null
}

/**
 * @param node Any node
 * @param methods Mock methods looked for
 * @returns The mock one of them is called on, or null when the node is no such call
 */
function mockUnder(
  node: ts.Node,
  methods: readonly string[],
): ts.Expression | null {
  return ts.isCallExpression(node) &&
    ts.isPropertyAccessExpression(node.expression) &&
    methods.includes(node.expression.name.text)
    ? unwrapped(node.expression.expression)
    : null
}

/**
 * @param expression A mock, bare or with `mockImplementation()` and its kin called on it
 * @returns The mock such a chain starts from
 */
function mockOf(expression: ts.Expression): ts.Expression {
  const mock = unwrapped(expression)
  const under = mockUnder(mock, MOCK_METHODS)

  return under === null ? mock : mockOf(under)
}

/**
 * Whether a mock takes the window requests: a `sendTableViewport` read off
 * another object, bare or under `vi.mocked()`, a spy on one, a const of the
 * file that holds one of these, or a const the file hands to a
 * `sendTableViewport`.
 *
 * @param mock The mock a replacement is called on
 * @param handlers The consts handed to a `sendTableViewport`
 * @returns Whether replacing what it does replaces a request handler
 */
function standsForRequest(
  mock: ts.Expression,
  handlers: ReadonlySet<ts.Node>,
): boolean {
  if (!ts.isIdentifier(mock)) {
    return isRequestMock(mock)
  }
  const held = constValue(mock)

  return (
    held !== null &&
    (handlers.has(held) ||
      (ts.isExpression(held) && isRequestMock(mockOf(held))))
  )
}

/**
 * Judges one written value. A function is judged by its body; a mock by what
 * it is handed and by the functions its chain puts in place; a const of the
 * file by what it holds; the `sendTableViewport` of another connection and a
 * spy on one are written elsewhere and pass, and a function put in their place
 * is judged where it is put.
 *
 * @param value The written value
 * @param handlers Collects what the consts the value goes through hold
 * @param seen Values already being judged, so a const naming itself ends
 * @returns The tail of a report line, or null when the value only records or hands on
 */
function judge(
  value: ts.Node,
  handlers: Set<ts.Node>,
  seen: Set<ts.Node>,
): string | null {
  const read = ts.isExpression(value) ? unwrapped(value) : value
  if (seen.has(read)) {
    return UNREAD
  }
  seen.add(read)

  if (
    ts.isArrowFunction(read) ||
    ts.isFunctionExpression(read) ||
    ts.isFunctionDeclaration(read) ||
    ts.isMethodDeclaration(read)
  ) {
    const call = read.body === undefined ? null : answeringCall(read.body)

    return call === null
      ? null
      : ` — this ${REQUEST_METHOD} calls ${call}${ANSWERS}`
  }
  if (ts.isIdentifier(read)) {
    const held = constValue(read)
    if (held === null) {
      return UNREAD
    }
    handlers.add(held)

    return judge(held, handlers, seen)
  }
  if (ts.isExpression(read) && isRequestMock(mockOf(read))) {
    return null
  }
  if (ts.isCallExpression(read) && isVitest(read.expression, MOCK_FACTORY)) {
    const handed = read.arguments[0]

    return handed === undefined ? null : judge(handed, handlers, seen)
  }
  const under = mockUnder(read, MOCK_METHODS)
  if (under !== null) {
    const replaced =
      ts.isCallExpression(read) && mockUnder(read, MOCK_REPLACEMENTS) !== null
        ? read.arguments[0]
        : undefined

    return (
      judge(under, handlers, seen) ??
      (replaced === undefined ? null : judge(replaced, handlers, seen))
    )
  }

  return UNREAD
}

/**
 * The first call in a handler's body that neither records the request nor
 * hands it on, nested functions included.
 *
 * @param body Body of the handler
 * @returns How the report names the call, or null when every call is allowed
 */
function answeringCall(body: ts.Node): string | null {
  let found: string | null = null

  const visit = (node: ts.Node): void => {
    if (found !== null) {
      return
    }
    if (ts.isCallExpression(node)) {
      const callee = unwrapped(node.expression)
      if (ts.isPropertyAccessExpression(callee)) {
        if (!ALLOWED_MEMBER_CALLS.includes(callee.name.text)) {
          found = `${callee.name.text}()`
        }
      } else {
        found = ts.isIdentifier(callee) ? `${callee.text}()` : 'a function'
      }
    }
    ts.forEachChild(node, visit)
  }
  visit(body)

  return found
}

/**
 * What a name holds: the initializer of the nearest `const` of that name, or
 * the function declared under it, looked up through the enclosing blocks and
 * the file. A parameter of an enclosing function hides it, and so does a
 * `let` or a destructured name: those are not read.
 *
 * @param name The identifier, at the place it is used
 * @returns The held value, or null when the file does not prove one
 */
function constValue(name: ts.Identifier): ts.Node | null {
  for (
    let scope: ts.Node | undefined = name.parent;
    scope !== undefined;
    scope = scope.parent
  ) {
    if (
      ts.isFunctionLike(scope) &&
      scope.parameters.some((parameter) => binds(parameter.name, name.text))
    ) {
      return null
    }
    if (!ts.isBlock(scope) && !ts.isSourceFile(scope)) {
      continue
    }
    for (const statement of scope.statements) {
      if (
        ts.isFunctionDeclaration(statement) &&
        statement.name?.text === name.text
      ) {
        return statement
      }
      if (!ts.isVariableStatement(statement)) {
        continue
      }
      for (const declaration of statement.declarationList.declarations) {
        if (!binds(declaration.name, name.text)) {
          continue
        }
        const isConst =
          (statement.declarationList.flags & ts.NodeFlags.Const) !== 0

        return isConst && ts.isIdentifier(declaration.name)
          ? (declaration.initializer ?? null)
          : null
      }
    }
  }

  return null
}

/**
 * @param binding A declared name: an identifier or a destructuring pattern
 * @param text The name looked for
 * @returns Whether the binding declares that name
 */
function binds(binding: ts.BindingName, text: string): boolean {
  if (ts.isIdentifier(binding)) {
    return binding.text === text
  }

  return binding.elements.some(
    (element) => ts.isBindingElement(element) && binds(element.name, text),
  )
}

/**
 * @param name Name of a member, as an object literal or a class writes it
 * @returns Whether the member is `sendTableViewport`
 */
function isRequestMethod(name: ts.PropertyName): boolean {
  return (
    (ts.isIdentifier(name) || ts.isStringLiteral(name)) &&
    name.text === REQUEST_METHOD
  )
}

/**
 * @param node Any node
 * @returns Whether it reads the `sendTableViewport` member of something
 */
function isRequestMember(node: ts.Node): boolean {
  return (
    ts.isPropertyAccessExpression(node) && node.name.text === REQUEST_METHOD
  )
}

/**
 * @param node Any node
 * @returns Whether it is the `sendTableViewport` of another object, bare or under `vi.mocked()`, or a spy on one
 */
function isRequestMock(node: ts.Node): boolean {
  if (isRequestMember(node) || isRequestSpy(node)) {
    return true
  }
  if (!ts.isCallExpression(node) || !isVitest(node.expression, MOCK_CAST)) {
    return false
  }
  const member = node.arguments[0]

  return member !== undefined && isRequestMember(member)
}

/**
 * @param node Any node
 * @returns Whether it is `vi.spyOn(<anything>, 'sendTableViewport')`
 */
function isRequestSpy(node: ts.Node): boolean {
  if (!ts.isCallExpression(node) || !isVitest(node.expression, SPY_FACTORY)) {
    return false
  }
  const member = node.arguments[1]

  return (
    member !== undefined &&
    ts.isStringLiteral(member) &&
    member.text === REQUEST_METHOD
  )
}

/**
 * @param callee The expression a call is made on
 * @param member The vitest member looked for
 * @returns Whether the callee is that member of `vi`
 */
function isVitest(callee: ts.Expression, member: string): boolean {
  return (
    ts.isPropertyAccessExpression(callee) &&
    ts.isIdentifier(callee.expression) &&
    callee.expression.text === VITEST_OBJECT &&
    callee.name.text === member
  )
}

/**
 * @param expression Any expression
 * @returns The expression under its parentheses, type assertions and non-null marks
 */
function unwrapped(expression: ts.Expression): ts.Expression {
  let inner = expression
  while (
    ts.isParenthesizedExpression(inner) ||
    ts.isAsExpression(inner) ||
    ts.isSatisfiesExpression(inner) ||
    ts.isNonNullExpression(inner)
  ) {
    inner = inner.expression
  }

  return inner
}

/**
 * @param repositoryRoot Absolute path of the repository root
 * @returns Scanned roots, relative to it: the SDK workspace, then each demo's frontend
 */
function scannedRoots(repositoryRoot: string): string[] {
  const demoDirectory = join(repositoryRoot, DEMO_DIRECTORY)
  const demos = existsSync(demoDirectory)
    ? readdirSync(demoDirectory, { withFileTypes: true })
        .filter((entry) => entry.isDirectory())
        .map((entry) => `${DEMO_DIRECTORY}/${entry.name}/${DEMO_FRONTEND}`)
    : []

  return [FRAMEWORK_ROOT, ...demos].filter((root) =>
    existsSync(join(repositoryRoot, root)),
  )
}

/**
 * @param directory Absolute path of the directory to walk
 * @param repositoryRoot Absolute path of the repository root, which the paths are made relative to
 * @returns Paths of the read files below the directory, relative to the repository root
 */
function sourceFiles(directory: string, repositoryRoot: string): string[] {
  const files: string[] = []

  for (const entry of readdirSync(directory, { withFileTypes: true })) {
    if (entry.isDirectory() && SKIPPED_DIRECTORIES.includes(entry.name)) {
      continue
    }
    const full = join(directory, entry.name)
    const relativePath = relative(repositoryRoot, full).split(sep).join('/')
    if (EXCLUDED_PATHS.includes(relativePath)) {
      continue
    }
    if (entry.isDirectory()) {
      files.push(...sourceFiles(full, repositoryRoot))
    } else if (
      SOURCE_EXTENSIONS.some((extension) => entry.name.endsWith(extension))
    ) {
      files.push(relativePath)
    }
  }

  return files
}
