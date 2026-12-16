import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { basename, join, relative, sep } from 'node:path'
import {
  NodeTypes,
  parse as parseVue,
  type TextNode,
  type TemplateChildNode,
} from '@vue/compiler-dom'
import ts from 'typescript'
import { LAYERS, unwrap } from './adminPages.js'

const FRAMEWORK = 'framework'
const CHAT = 'demo/chat'
const FRONTEND = 'framework/frontend'
const CORE = `${FRONTEND}/core/src`
const CHAT_SOURCE = `${CHAT}/frontend/src`
const SDK_CONNECTION = `${CORE}/connection/HilosConnection.ts`
const SDK_ACTIONS = `${CORE}/connection/actionLifecycle.ts`
const PAGE_SUBSCRIPTION = `${CORE}/subscription/PageSubscription.ts`
const UNBUILT_REGISTRY = `${CORE}/routing/hilosUnbuiltPages.ts`
const SUPERFAN_PAGES = ['hilos_superfan', 'hilos_superfans']
const EXCLUDED_SOURCE_DIRECTORIES = [
  '.git',
  'node_modules',
  'vendor',
  '__tests__',
  'e2e',
  'fixtures',
  'test',
  'tests',
]

const CONDITIONS = {
  page_update_subscription: { owner: FRAMEWORK, kind: 'frame' },
  group_update_subscription: { owner: FRAMEWORK, kind: 'frame' },
  superfan_agent_run_start: { owner: CHAT, kind: 'action' },
  superfan_agent_run_stop: { owner: CHAT, kind: 'action' },
} as const

type WireName = keyof typeof CONDITIONS

interface Finding {
  path: string
  line: number
  message: string
}

interface VueRange {
  start: number
  end: number
  line: number
  sourceLines?: number[]
}

interface VueSource {
  text: string
  ranges: VueRange[]
  kind: ts.ScriptKind
  setupStart?: number
  optionsBindingsStart?: number
}

/**
 * Check the four outgoing contracts whose browser proof is conditional.
 *
 * @param root Repository or fixture root.
 * @param browserProofs Sample addresses named by the owner's browser tests.
 * @returns Findings for unconfirmed uses, missing browser proofs and unreadable sources.
 */
export function checkBrowserSurface(
  root: string,
  browserProofs: (owner: string) => ReadonlySet<string>,
): Finding[] {
  return new BrowserSurface(root).check(browserProofs)
}

class BrowserSurface {
  private readonly findings: Finding[] = []
  private readonly vueSources = new Map<string, VueSource>()
  private readonly program: ts.Program
  private readonly checker: ts.TypeChecker
  private readonly sent = new Set<WireName>()
  private readonly used = new Set<ts.Node>()
  private readonly constants = new Map<ts.Node, WireName>()
  private chatViewBuilt = false

  constructor(private readonly root: string) {
    const sources = new Set(sourcePaths(root))
    const options: ts.CompilerOptions = {
      allowJs: true,
      allowNonTsExtensions: true,
      jsx: ts.JsxEmit.Preserve,
      module: ts.ModuleKind.ESNext,
      moduleDetection: ts.ModuleDetectionKind.Force,
      moduleResolution: ts.ModuleResolutionKind.Bundler,
      noLib: true,
      strictNullChecks: true,
      target: ts.ScriptTarget.Latest,
      types: [],
      paths: coreSourcePaths(root, sources),
    }
    const host = ts.createCompilerHost(options)
    host.getCurrentDirectory = () => root
    host.fileExists = (file) => sources.has(file)
    host.getSourceFile = (file, languageVersion) => {
      if (!sources.has(file)) return undefined
      const text = readFileSync(file, 'utf8')
      if (!file.endsWith('.vue'))
        return ts.createSourceFile(file, text, languageVersion, true)
      const vue = readVue(file, text, (line, message) => {
        this.unreadable(this.path(file), line, message)
      })
      this.vueSources.set(file, vue)
      return ts.createSourceFile(
        file,
        vue.text,
        languageVersion,
        true,
        vue.kind,
      )
    }
    const moduleCache = ts.createModuleResolutionCache(
      root,
      (file) => file,
      options,
    )
    host.resolveModuleNameLiterals = (literals, file) =>
      literals.map(({ text }) => {
        if (text.startsWith('.') && text.endsWith('.vue')) {
          const resolvedFileName = join(file, '..', text)
          return {
            resolvedModule: sources.has(resolvedFileName)
              ? { resolvedFileName, extension: ts.Extension.Ts }
              : undefined,
          }
        }
        return ts.resolveModuleName(text, file, options, host, moduleCache)
      })
    this.program = ts.createProgram([...sources], options, host)
    this.checker = this.program.getTypeChecker()
  }

  check(browserProofs: (owner: string) => ReadonlySet<string>): Finding[] {
    for (const diagnostic of this.program.getSyntacticDiagnostics()) {
      if (!diagnostic.file) continue
      const { path, line } = this.site(diagnostic.file, diagnostic.start ?? 0)
      this.unreadable(
        path,
        line,
        ts.flattenDiagnosticMessageText(diagnostic.messageText, ' '),
      )
    }

    // Discover the literal origins across the SDK before limiting action uses to Chat.
    const findConstants = (node: ts.Node): void => {
      if (ts.isVariableDeclaration(node) || ts.isExportAssignment(node)) {
        const literal = staticLiteral(node)
        const name = literal && wireName(literal)
        if (literal && name) this.constants.set(literal, name)
      }
      ts.forEachChild(node, findConstants)
    }
    const files = this.program.getSourceFiles()
    for (const file of files) ts.forEachChild(file, findConstants)
    for (const file of files) this.inspect(file)
    for (const [literal, name] of this.constants) {
      if (
        !this.used.has(literal) &&
        this.applies(name, literal.getSourceFile())
      ) {
        this.unconfirmed(literal, name)
      }
    }

    const superfanOpen =
      existsSync(join(this.root, CHAT)) &&
      (this.chatViewBuilt || this.sdkViewBuilt())
    for (const name of Object.keys(CONDITIONS) as WireName[]) {
      const { owner, kind } = CONDITIONS[name]
      if (!this.sent.has(name) && !(owner === CHAT && superfanOpen)) continue
      const address = `${kind}/${name}.json`
      if (!browserProofs(owner).has(address)) {
        this.findings.push({
          path: samplePath(name),
          line: 1,
          message: `no browser test names '${address}'`,
        })
      }
    }
    return this.findings
  }

  private inspect(file: ts.SourceFile): void {
    const written = this.writtenOptionsSymbols(file)
    const inChat = this.path(file.fileName).startsWith(`${CHAT_SOURCE}/`)
    if (this.path(file.fileName) === `${CHAT_SOURCE}/App.vue`) {
      this.chatViewBuilt ||= this.hasSuperfanMap(
        this.initializer(
          this.checker.resolveName(
            'pages',
            this.vueBindingScope(file),
            ts.SymbolFlags.Value,
            false,
          ),
        ),
      )
    }
    const visit = (node: ts.Node): void => {
      if (inChat && !this.chatViewBuilt && ts.isCallExpression(node)) {
        this.chatViewBuilt = this.registersSuperfanView(node)
      }
      if (isRead(node)) {
        const symbol = ts.isStringLiteralLike(node)
          ? undefined
          : this.referenceSymbol(node, written)
        const literal = ts.isStringLiteralLike(node)
          ? node
          : this.referenceLiteral(symbol)
        const name = literal && wireName(literal)
        if (
          literal &&
          name &&
          this.applies(name, file) &&
          (node !== literal || !this.constants.has(node))
        ) {
          this.used.add(literal)
          if (
            literal.getSourceFile() === file &&
            (node === literal ||
              (ts.isIdentifier(node) &&
                symbol?.valueDeclaration !== undefined)) &&
            this.isSend(node, CONDITIONS[name].kind)
          ) {
            this.sent.add(name)
          } else {
            this.unconfirmed(node, name)
          }
        }
      }
      ts.forEachChild(node, visit)
    }
    ts.forEachChild(file, visit)
  }

  private writtenOptionsSymbols(file: ts.SourceFile): ReadonlySet<ts.Symbol> {
    const written = new Set<ts.Symbol>()
    if (this.vueSources.get(file.fileName)?.optionsBindingsStart === undefined)
      return written

    // A handler can change a published value before another handler reads it.
    const visit = (node: ts.Node): void => {
      if (ts.isIdentifier(node) && isWriteTarget(node)) {
        const symbol = this.valueSymbol(node)
        if (symbol) written.add(symbol)
      }
      ts.forEachChild(node, visit)
    }
    ts.forEachChild(file, visit)
    return written
  }

  private vueBindingScope(file: ts.SourceFile): ts.Node {
    const setup = file.statements.at(-1)
    if (
      !setup ||
      !ts.isExpressionStatement(setup) ||
      setup.getStart(file) !== this.vueSources.get(file.fileName)?.setupStart
    )
      return file
    const expression = unwrap(setup.expression)
    return ts.isFunctionExpression(expression) ? expression.body : file
  }

  private referenceSymbol(
    node:
      ts.Identifier | ts.PropertyAccessExpression | ts.ElementAccessExpression,
    written: ReadonlySet<ts.Symbol>,
  ): ts.Symbol | undefined {
    const symbol = this.valueSymbol(node)
    if (!symbol) return undefined
    const binding = symbol.valueDeclaration
    if (
      !binding ||
      !ts.isBindingElement(binding) ||
      !ts.isIdentifier(binding.name)
    )
      return symbol
    const file = binding.getSourceFile()
    if (
      binding.parent.getStart(file) !==
      this.vueSources.get(file.fileName)?.optionsBindingsStart
    )
      return symbol
    if (written.has(symbol)) return undefined

    // Follow the published value in its own scope, even when its type has widened.
    // A later spread or computed key may supply a different value.
    const name = binding.name.text
    const properties = returnedSetup(file)?.published.properties
    const entry = properties
      ?.slice()
      .reverse()
      .find(
        (property) =>
          !property.name ||
          ts.isComputedPropertyName(property.name) ||
          propertyName(property.name) === name,
      )
    if (entry && ts.isShorthandPropertyAssignment(entry))
      return this.valueSymbol(entry.name)
    if (entry && ts.isPropertyAssignment(entry)) {
      const value = unwrap(entry.initializer)
      if (ts.isIdentifier(value)) return this.valueSymbol(value)
    }
    return undefined
  }

  private referenceLiteral(
    symbol: ts.Symbol | undefined,
  ): ts.StringLiteralLike | undefined {
    const target = this.target(symbol)
    return target &&
      (ts.isVariableDeclaration(target) || ts.isExportAssignment(target))
      ? staticLiteral(target)
      : undefined
  }

  private valueSymbol(
    node:
      ts.Identifier | ts.PropertyAccessExpression | ts.ElementAccessExpression,
  ): ts.Symbol | undefined {
    if (
      ts.isShorthandPropertyAssignment(node.parent) &&
      node.parent.name === node
    )
      return this.checker.getShorthandAssignmentValueSymbol(node.parent)
    if (ts.isPropertyAccessExpression(node))
      return this.checker.getSymbolAtLocation(node.name)
    if (ts.isElementAccessExpression(node)) {
      return ts.isStringLiteralLike(node.argumentExpression)
        ? this.checker.getPropertyOfType(
            this.checker.getTypeAtLocation(node.expression),
            node.argumentExpression.text,
          )
        : undefined
    }
    return this.checker.getSymbolAtLocation(node)
  }

  private target(symbol: ts.Symbol | undefined): ts.Declaration | undefined {
    if (symbol && (symbol.flags & ts.SymbolFlags.Alias) !== 0)
      symbol = this.checker.getAliasedSymbol(symbol)
    return symbol?.valueDeclaration
  }

  private isSend(use: ts.Node, kind: 'frame' | 'action'): boolean {
    for (
      let node = use.parent;
      node && !ts.isStatement(node);
      node = node.parent
    ) {
      if (
        !ts.isCallExpression(node) ||
        !ts.isPropertyAccessExpression(node.expression)
      )
        continue
      const callee = node.expression
      const method = callee.name.text
      const argument = node.arguments[0]
      if (!argument) continue
      if (kind === 'frame') {
        if (
          method === 'send' &&
          this.frameType(argument) === use &&
          (this.sdkMethod(callee, SDK_CONNECTION, 'HilosConnection') ||
            this.sdkMethod(
              callee,
              PAGE_SUBSCRIPTION,
              'PageSubscriptionConnection',
            ) ||
            this.isSdkSocket(callee.expression))
        )
          return true
      } else if (unwrap(argument) === use) {
        if (
          method === 'sendAction' &&
          this.sdkMethod(callee, SDK_CONNECTION, 'HilosConnection')
        )
          return true
        if (
          method === 'dispatch' &&
          this.sdkMethod(callee, SDK_ACTIONS, 'ActionLifecycle')
        )
          return true
      }
    }
    return false
  }

  private sdkMethod(
    callee: ts.PropertyAccessExpression,
    path: string,
    owner: string,
  ): boolean {
    const type = this.checker.getNonNullableType(
      this.checker.getTypeAtLocation(callee.expression),
    )
    const types = type.isUnion() ? type.types : [type]
    return types.every((part) =>
      this.checker
        .getPropertyOfType(part, callee.name.text)
        ?.declarations?.some((declaration) =>
          this.memberOf(declaration, path, owner),
        ),
    )
  }

  private memberOf(
    declaration: ts.Declaration,
    path: string,
    owner: string,
  ): boolean {
    return (
      this.path(declaration.getSourceFile().fileName) === path &&
      (ts.isClassDeclaration(declaration.parent) ||
        ts.isInterfaceDeclaration(declaration.parent)) &&
      ts.isSourceFile(declaration.parent.parent) &&
      declaration.parent.name?.text === owner
    )
  }

  private isSdkSocket(receiver: ts.Expression): boolean {
    receiver = unwrap(receiver)
    if (
      !ts.isPropertyAccessExpression(receiver) ||
      receiver.name.text !== 'socket' ||
      receiver.expression.kind !== ts.SyntaxKind.ThisKeyword
    )
      return false
    const field = this.checker.getSymbolAtLocation(
      receiver.name,
    )?.valueDeclaration
    return (
      field !== undefined &&
      this.memberOf(field, SDK_CONNECTION, 'HilosConnection')
    )
  }

  private frameType(argument: ts.Expression): ts.Expression | undefined {
    argument = unwrap(argument)
    if (
      !ts.isCallExpression(argument) ||
      !isMember(argument.expression, 'JSON', 'stringify') ||
      this.checker.getSymbolAtLocation(argument.expression.expression)
    )
      return undefined
    const frame = argument.arguments[0] && unwrap(argument.arguments[0])
    if (!frame || !ts.isObjectLiteralExpression(frame)) return undefined
    let type: ts.Expression | undefined
    for (const property of frame.properties) {
      if (
        ts.isSpreadAssignment(property) ||
        ts.isComputedPropertyName(property.name)
      ) {
        type = undefined
      } else if (propertyName(property.name) === 'type') {
        type = ts.isPropertyAssignment(property)
          ? unwrap(property.initializer)
          : ts.isShorthandPropertyAssignment(property)
            ? property.name
            : undefined
      }
    }
    return type
  }

  private sdkViewBuilt(): boolean {
    const file = this.program.getSourceFile(join(this.root, UNBUILT_REGISTRY))
    const registry =
      file &&
      this.checker.resolveName(
        'HILOS_UNBUILT_PAGES',
        file,
        ts.SymbolFlags.Value,
        false,
      )
    const entries = this.fields(this.initializer(registry))
    return SUPERFAN_PAGES.some((page) => {
      const layers = this.resolve(entries.get(page))
      return (
        !layers ||
        !ts.isArrayLiteralExpression(layers) ||
        LAYERS.some(
          (layer) =>
            !layers.elements.some(
              (entry) => ts.isStringLiteralLike(entry) && entry.text === layer,
            ),
        )
      )
    })
  }

  private registersSuperfanView(call: ts.CallExpression): boolean {
    if (
      !ts.isIdentifier(call.expression) &&
      !ts.isPropertyAccessExpression(call.expression)
    )
      return false
    const target = this.target(this.valueSymbol(call.expression))
    const name =
      target && ts.isFunctionDeclaration(target)
        ? target.name?.text
        : propertyName(
            ts.isIdentifier(call.expression)
              ? call.expression
              : call.expression.name,
          )
    const views =
      name === 'bootHilos'
        ? this.fields(call.arguments[0]).get('projectViews')
        : name === 'hilosUnbuiltPages'
          ? call.arguments[1]
          : undefined
    const list = this.resolve(views)
    if (!list) return false
    if (ts.isArrayLiteralExpression(list))
      return list.elements.some((entry) =>
        SUPERFAN_PAGES.includes(this.pageName(entry) ?? ''),
      )
    return (
      ts.isCallExpression(list) &&
      isMember(list.expression, 'Object', 'keys') &&
      this.hasSuperfanMap(list.arguments[0])
    )
  }

  private hasSuperfanMap(expression: ts.Expression | undefined): boolean {
    const fields = this.fields(expression)
    return SUPERFAN_PAGES.some((page) => fields.has(page))
  }

  private fields(
    expression: ts.Expression | undefined,
    seen = new Set<ts.Node>(),
  ): Map<string, ts.Expression> {
    const object = this.resolve(expression)
    const result = new Map<string, ts.Expression>()
    if (!object || !ts.isObjectLiteralExpression(object) || seen.has(object))
      return result
    seen.add(object)
    for (const entry of object.properties) {
      if (ts.isSpreadAssignment(entry)) {
        for (const [name, value] of this.fields(entry.expression, seen))
          result.set(name, value)
        continue
      }
      const name = ts.isComputedPropertyName(entry.name)
        ? this.pageName(entry.name.expression)
        : propertyName(entry.name)
      if (name && ts.isPropertyAssignment(entry))
        result.set(name, entry.initializer)
      if (name && ts.isShorthandPropertyAssignment(entry))
        result.set(name, entry.name)
    }
    seen.delete(object)
    return result
  }

  private pageName(expression: ts.Expression): string | undefined {
    const value = this.resolve(expression)
    if (value && ts.isStringLiteralLike(value)) return value.text
    if (value && ts.isPropertyAccessExpression(value)) {
      if (isMember(value, 'HilosPages', 'SUPERFAN')) return 'hilos_superfan'
      if (isMember(value, 'HilosPages', 'SUPERFANS')) return 'hilos_superfans'
    }
    return undefined
  }

  private resolve(
    expression: ts.Expression | undefined,
  ): ts.Expression | undefined {
    const seen = new Set<ts.Node>()
    while (expression) {
      const node = unwrap(expression)
      if (seen.has(node)) return undefined
      seen.add(node)
      if (!ts.isIdentifier(node) && !ts.isPropertyAccessExpression(node))
        return node
      const value = this.initializer(this.valueSymbol(node))
      if (!value) return node
      expression = value
    }
    return undefined
  }

  private initializer(
    symbol: ts.Symbol | undefined,
  ): ts.Expression | undefined {
    const target = this.target(symbol)
    if (!target) return undefined
    if (ts.isShorthandPropertyAssignment(target)) return target.name
    if (ts.isVariableDeclaration(target) || ts.isPropertyAssignment(target))
      return target.initializer
    return undefined
  }

  private applies(name: WireName, file: ts.SourceFile): boolean {
    return (
      CONDITIONS[name].owner === FRAMEWORK ||
      this.path(file.fileName).startsWith(`${CHAT_SOURCE}/`)
    )
  }

  private path(file: string): string {
    return relative(this.root, file).split(sep).join('/')
  }

  private site(
    file: ts.SourceFile,
    offset: number,
  ): { path: string; line: number } {
    let range: VueRange | undefined
    for (const candidate of this.vueSources.get(file.fileName)?.ranges ?? []) {
      if (candidate.start > offset) break
      range = candidate
    }
    const virtualLine = file.getLineAndCharacterOfPosition(
      range ? Math.min(offset, range.end) : offset,
    ).line
    if (!range) return { path: this.path(file.fileName), line: virtualLine + 1 }
    const relativeLine =
      virtualLine - file.getLineAndCharacterOfPosition(range.start).line
    const line = range.sourceLines?.[relativeLine] ?? range.line + relativeLine
    return { path: this.path(file.fileName), line }
  }

  private unconfirmed(node: ts.Node, name: WireName): void {
    this.findings.push({
      ...this.site(node.getSourceFile(), node.getStart()),
      message: `cannot tie the name for '${samplePath(name)}' to an SDK send: put the static name in the send argument or a local string constant in the same module`,
    })
  }

  private unreadable(path: string, line: number, message: string): void {
    this.findings.push({
      path,
      line,
      message: `cannot parse browser source: ${message}`,
    })
  }
}

function samplePath(name: WireName): string {
  const { owner, kind } = CONDITIONS[name]
  return `${owner}/tests/wire-contracts/${kind}/${name}.json`
}

function propertyName(node: ts.PropertyName): string | undefined {
  return ts.isIdentifier(node) || ts.isStringLiteralLike(node)
    ? node.text
    : undefined
}

function isMember(
  node: ts.Expression,
  receiver: string,
  member: string,
): node is ts.PropertyAccessExpression {
  return (
    ts.isPropertyAccessExpression(node) &&
    ts.isIdentifier(node.expression) &&
    node.expression.text === receiver &&
    node.name.text === member
  )
}

function staticLiteral(
  declaration: ts.VariableDeclaration | ts.ExportAssignment,
): ts.StringLiteralLike | undefined {
  if (ts.isExportAssignment(declaration)) {
    const value = unwrap(declaration.expression)
    return ts.isStringLiteralLike(value) ? value : undefined
  }
  if (
    !ts.isVariableDeclarationList(declaration.parent) ||
    !(declaration.parent.flags & ts.NodeFlags.Const) ||
    !declaration.initializer
  )
    return undefined
  const value = unwrap(declaration.initializer)
  return ts.isStringLiteralLike(value) ? value : undefined
}

function wireName(literal: ts.StringLiteralLike): WireName | undefined {
  const name = literal.text as WireName
  return Object.hasOwn(CONDITIONS, name) &&
    literal.getText().slice(1, -1) === name
    ? name
    : undefined
}

function isWriteTarget(node: ts.Node): boolean {
  for (let parent = node.parent; parent; parent = node.parent) {
    if (ts.isBinaryExpression(parent)) {
      const operator = parent.operatorToken.kind
      return (
        parent.left === node &&
        operator >= ts.SyntaxKind.FirstAssignment &&
        operator <= ts.SyntaxKind.LastAssignment
      )
    }
    if (
      ts.isPrefixUnaryExpression(parent) ||
      ts.isPostfixUnaryExpression(parent)
    )
      return (
        parent.operator === ts.SyntaxKind.PlusPlusToken ||
        parent.operator === ts.SyntaxKind.MinusMinusToken
      )
    if (ts.isForInStatement(parent) || ts.isForOfStatement(parent))
      return parent.initializer === node

    if (
      ts.isParenthesizedExpression(parent) ||
      ts.isAsExpression(parent) ||
      ts.isTypeAssertionExpression(parent) ||
      ts.isSatisfiesExpression(parent) ||
      ts.isNonNullExpression(parent) ||
      ts.isArrayLiteralExpression(parent) ||
      ts.isSpreadElement(parent)
    ) {
      node = parent
    } else if (
      (ts.isShorthandPropertyAssignment(parent) && parent.name === node) ||
      (ts.isPropertyAssignment(parent) && parent.initializer === node) ||
      ts.isSpreadAssignment(parent)
    ) {
      node = parent.parent
    } else {
      return false
    }
  }
  return false
}

function isRead(
  node: ts.Node,
): node is
  | ts.Identifier
  | ts.PropertyAccessExpression
  | ts.ElementAccessExpression
  | ts.StringLiteralLike {
  if (
    !ts.isIdentifier(node) &&
    !ts.isPropertyAccessExpression(node) &&
    !ts.isElementAccessExpression(node) &&
    !ts.isStringLiteralLike(node)
  )
    return false
  const parent = node.parent
  return (
    !ts.isPartOfTypeNode(node) &&
    (!('name' in parent) ||
      parent.name !== node ||
      ts.isShorthandPropertyAssignment(parent)) &&
    !ts.isImportSpecifier(parent) &&
    !ts.isExportSpecifier(parent) &&
    !ts.isImportDeclaration(parent) &&
    !ts.isExportDeclaration(parent)
  )
}

function coreSourcePaths(
  root: string,
  sources: ReadonlySet<string>,
): NonNullable<ts.CompilerOptions['paths']> {
  const paths: NonNullable<ts.CompilerOptions['paths']> = {
    '@hilos/core': [
      join(root, CORE, 'index.ts'),
      join(root, CORE, 'base/index.ts'),
    ],
    '@hilos/core/*': [join(root, CORE, '*')],
  }
  const corePackage = join(root, FRONTEND, 'core')
  const manifest = join(corePackage, 'package.json')
  if (!existsSync(manifest)) return paths
  const { exports } = JSON.parse(readFileSync(manifest, 'utf8')) as {
    exports?: Record<string, { development?: string }>
  }
  for (const [subpath, conditions] of Object.entries(exports ?? {})) {
    if (!conditions?.development) continue
    const source = join(corePackage, conditions.development)
    if (!sources.has(source)) continue
    const name =
      subpath === '.' ? '@hilos/core' : `@hilos/core/${subpath.slice(2)}`
    paths[name] = [source]
  }
  return paths
}

function sourcePaths(root: string): string[] {
  const roots = ['core', ...LAYERS].map((layer) =>
    join(root, FRONTEND, layer, 'src'),
  )
  const demos = join(root, 'demo')
  if (existsSync(demos)) {
    for (const entry of readdirSync(demos, { withFileTypes: true }))
      if (entry.isDirectory())
        roots.push(join(demos, entry.name, 'frontend/src'))
  }
  return roots.filter(existsSync).flatMap(walkSources)
}

function walkSources(directory: string): string[] {
  return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    const path = join(directory, entry.name)
    if (entry.isDirectory()) {
      return EXCLUDED_SOURCE_DIRECTORIES.includes(entry.name)
        ? []
        : walkSources(path)
    }
    return entry.isFile() &&
      /\.(?:ts|tsx|js|jsx|vue)$/.test(entry.name) &&
      !/\.(?:test|spec|e2e)\.|\.d\.ts$/.test(entry.name)
      ? [path]
      : []
  })
}

function readVue(
  file: string,
  source: string,
  unreadable: (line: number, message: string) => void,
): VueSource {
  const sfc = parseVue(source, {
    parseMode: 'sfc',
    comments: false,
    onError: (error) => unreadable(error.loc?.start.line ?? 1, error.message),
  })
  const vue: VueSource = { text: '', ranges: [], kind: ts.ScriptKind.TS }
  const append = (text: string, line: number, raw = text): void => {
    const start = vue.text.length
    vue.text += text
    const sourceLines = raw === text ? undefined : vueAttributeLines(raw, line)
    vue.ranges.push({ start, end: vue.text.length, line, sourceLines })
  }
  let setup: TextNode | undefined
  let generic: TextNode | undefined
  for (const block of sfc.children) {
    if (block.type !== NodeTypes.ELEMENT || block.tag !== 'script') continue
    const script = block.children[0]
    if (script?.type !== NodeTypes.TEXT) continue
    if (
      block.props.some(
        (prop) =>
          prop.type === NodeTypes.ATTRIBUTE &&
          prop.name === 'lang' &&
          ['jsx', 'tsx'].includes(prop.value?.content ?? ''),
      )
    )
      vue.kind = ts.ScriptKind.TSX
    if (
      block.props.some(
        (prop) => prop.type === NodeTypes.ATTRIBUTE && prop.name === 'setup',
      )
    ) {
      setup = script
      const attribute = block.props.find(
        (prop) => prop.type === NodeTypes.ATTRIBUTE && prop.name === 'generic',
      )
      if (attribute?.type === NodeTypes.ATTRIBUTE) generic = attribute.value
      continue
    }
    append(script.content, script.loc.start.line)
    vue.text += '\n;\n'
  }

  const templates = sfc.children.filter(
    (block) => block.type === NodeTypes.ELEMENT && block.tag === 'template',
  )
  const optionsSetup =
    !setup && templates.length
      ? returnedSetup(
          ts.createSourceFile(
            'options',
            vue.text,
            ts.ScriptTarget.Latest,
            false,
            vue.kind,
          ),
        )
      : undefined
  const optionsBindings = optionsSetup
    ? returnedSetupNames(optionsSetup.published)
    : []

  // Vue keeps setup locals and type parameters in render scope. Imports and
  // named type exports belong to the module that other files can import.
  if (setup) {
    const parsed = ts.createSourceFile(
      'setup',
      setup.content,
      ts.ScriptTarget.Latest,
      false,
      vue.kind,
    )
    let body = ''
    let previousEnd = 0
    for (const statement of parsed.statements) {
      if (!isSetupModuleStatement(statement)) continue
      const start = statement.getStart(parsed)
      const line = parsed.getLineAndCharacterOfPosition(start).line
      const text = setup.content.slice(start, statement.end)
      append(text, setup.loc.start.line + line)
      vue.text += '\n;\n'
      body += setup.content.slice(previousEnd, start)
      body += text.replace(/[^\r\n\u2028\u2029]/g, ' ')
      previousEnd = statement.end
    }
    vue.setupStart = vue.text.length
    vue.text += '(async function'
    if (generic?.content.trim()) {
      vue.text += '<'
      append(generic.content, generic.loc.start.line, generic.loc.source)
      vue.text += '\n>'
    }
    vue.text += '() {\n'
    append(body + setup.content.slice(previousEnd), setup.loc.start.line)
    vue.text += '\n;\n'
  } else if (optionsSetup && optionsBindings.length) {
    let resultType = 'Bindings'
    if (
      optionsSetup.method.modifiers?.some(
        ({ kind }) => kind === ts.SyntaxKind.AsyncKeyword,
      )
    ) {
      // The source-only program needs the Promise shape to infer async returns.
      vue.text +=
        'declare global { interface Promise<T> { then(onfulfilled: (value: T) => unknown): unknown } }\n'
      resultType =
        'Bindings extends globalThis.Promise<infer Published> ? Published : never'
    }
    const module = JSON.stringify(`./${basename(file)}`)
    const setupType = `typeof import(${module}).default['setup']`
    vue.text += '(('
    vue.optionsBindingsStart = vue.text.length
    vue.text += `{ ${optionsBindings.join(', ')} }: ${setupType} extends (...args: never[]) => infer Bindings ? ${resultType} : never) => {\n`
  }

  // Put each live handler in its own function so the checker binds script
  // names and still gives the handler and the template their own locals.
  const readEvents = (node: TemplateChildNode, scopes: string[]): void => {
    if (
      node.type !== NodeTypes.ELEMENT ||
      ['script', 'style'].includes(node.tag)
    )
      return
    const bindings = [...scopes]
    for (const prop of node.props) {
      if (prop.type !== NodeTypes.DIRECTIVE) continue
      if (
        prop.name === 'slot' &&
        prop.exp?.type === NodeTypes.SIMPLE_EXPRESSION
      )
        bindings.push(prop.exp.content)
      if (prop.name === 'for' && prop.forParseResult) {
        const { value, key, index } = prop.forParseResult
        const names = [value, key, index].flatMap((part) =>
          part?.type === NodeTypes.SIMPLE_EXPRESSION ? [part.content] : [],
        )
        if (names.length) bindings.push(names.join(', '))
      }
    }
    for (const prop of node.props) {
      if (
        prop.type !== NodeTypes.DIRECTIVE ||
        prop.name !== 'on' ||
        prop.exp?.type !== NodeTypes.SIMPLE_EXPRESSION
      )
        continue
      for (const binding of bindings) vue.text += `( (${binding}) => {\n`
      vue.text += '( ($event) => {\n'
      append(prop.exp.content, prop.exp.loc.start.line, prop.exp.loc.source)
      vue.text += '\n})\n' + '})\n'.repeat(bindings.length) + ';\n'
    }
    for (const child of node.children) readEvents(child, bindings)
  }
  for (const block of templates) readEvents(block, [])
  if (setup || optionsBindings.length) vue.text += '});\n'
  return vue
}

function isSetupModuleStatement(statement: ts.Statement): boolean {
  if (ts.isImportDeclaration(statement)) return true
  if (ts.isExportDeclaration(statement))
    return (
      statement.isTypeOnly &&
      statement.exportClause !== undefined &&
      ts.isNamedExports(statement.exportClause)
    )
  return (
    (ts.isInterfaceDeclaration(statement) ||
      ts.isTypeAliasDeclaration(statement)) &&
    statement.modifiers?.some(
      ({ kind }) => kind === ts.SyntaxKind.ExportKeyword,
    ) === true
  )
}

function returnedSetup(script: ts.SourceFile):
  | {
      method: ts.MethodDeclaration
      published: ts.ObjectLiteralExpression
    }
  | undefined {
  const exported = script.statements.find(ts.isExportAssignment)
  if (!exported || exported.isExportEquals) return undefined
  const options = unwrap(exported.expression)
  if (!ts.isObjectLiteralExpression(options)) return undefined
  const setup = options.properties.find(
    (entry) =>
      ts.isMethodDeclaration(entry) && propertyName(entry.name) === 'setup',
  )
  if (!setup || !ts.isMethodDeclaration(setup)) return undefined
  const returned = setup.body?.statements.find(ts.isReturnStatement)?.expression
  if (!returned) return undefined
  const published = unwrap(returned)
  return ts.isObjectLiteralExpression(published)
    ? { method: setup, published }
    : undefined
}

function returnedSetupNames(published: ts.ObjectLiteralExpression): string[] {
  const names = new Set<string>()
  const scanner = ts.createScanner(ts.ScriptTarget.Latest, false)
  for (const entry of published.properties) {
    const name = entry.name && propertyName(entry.name)
    if (!name) continue
    scanner.setText(name)
    scanner.scan()
    if (
      scanner.isIdentifier() &&
      scanner.getTokenValue() === name &&
      scanner.getTextPos() === name.length
    )
      names.add(name)
  }
  return [...names]
}

// Vue supplies decoded attribute text to TypeScript. Only line-producing
// references can change the line map, including a reference paired with a CR or LF.
function vueAttributeLines(raw: string, line: number): number[] {
  const lines = [line]
  let previousEnd = -1
  let previousCR = false
  let previousPhysicalCR = false
  for (const match of raw.matchAll(
    /[\r\n\u2028\u2029]|&NewLine;|&#(?:(\d+)|[xX]([\da-fA-F]+));?/g,
  )) {
    const [token, decimal, hex] = match
    const physical = token.length === 1
    const code = physical
      ? token.charCodeAt(0)
      : hex
        ? Number.parseInt(hex, 16)
        : Number(decimal ?? 10)
    if (code !== 10 && code !== 13 && code !== 0x2028 && code !== 0x2029)
      continue

    const pair = code === 10 && previousCR && previousEnd === match.index
    if (physical && !(pair && previousPhysicalCR)) line++
    if (pair) lines[lines.length - 1] = line
    else lines.push(line)
    previousEnd = match.index + token.length
    previousCR = code === 13
    previousPhysicalCR = physical && previousCR
  }
  return lines
}
