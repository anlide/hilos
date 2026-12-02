// A page that draws its own crumbs still needs a catalog identity when a 404
// replaces its view. The registered page owns that identity, including when a
// child component draws the trail or every link in it leads somewhere else.
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { dirname, join, relative } from 'node:path'
import { parserOptions as vueParser } from '@vue/compiler-dom'
import ts from 'typescript'

import {
  moduleSource,
  namedDynamicImport,
  resolveModule,
} from './adminModules.js'
import {
  KEYS_PATH,
  readPages,
  filesUnder,
  site,
  source,
  unwrap,
  type Layer,
  type Site,
} from './adminPages.js'
import { readTemplates, visitElements } from './tableLiveRoomMarkup.js'

export const PAGE_404_BREADCRUMB_CATALOG_RULE_ID = 'PAGE-404-BREADCRUMB-CATALOG'

const BASE_CATALOG = 'framework/backend/Database/Pages/HilosPageCatalog.php'
const ENTRIES = {
  vue: 'App.vue',
  react: 'App.tsx',
  angular: 'app/app.ts',
} as const

function report(at: Site, reason: string): string {
  return `${PAGE_404_BREADCRUMB_CATALOG_RULE_ID} ${at.path}:${at.line} — ${reason}`
}

class DeclarationError extends Error {
  constructor(at: Site, reason: string) {
    super(report(at, reason))
  }
}

function read(root: string, path: string): string {
  if (!existsSync(join(root, path)))
    throw new DeclarationError(
      { path, line: 1 },
      'cannot find the declared source file',
    )
  return readFileSync(join(root, path), 'utf8')
}

function position(path: string, text: string, offset: number): Site {
  return { path, line: text.slice(0, offset).split('\n').length }
}

// Only array keys at the outer level count as pages. Labels, parent keys,
// dashboardSections() and the arguments of array_replace() are all values.
class PhpSource {
  readonly text: string
  readonly namespace: string
  readonly constants: Map<string, RegExpExecArray>
  private readonly imports = new Map<string, string>()

  constructor(
    readonly path: string,
    source: string,
  ) {
    this.text = source.replace(
      /'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|\/\*[\s\S]*?\*\/|\/\/[^\n]*|#[^\n]*/g,
      (token) => (/^['"]/.test(token) ? token : token.replace(/[^\n]/g, ' ')),
    )
    this.constants = new Map(
      [
        ...this.text.matchAll(/\bconst\s+(?:string\s+)?(\w+)\s*=\s*([^;]+);/g),
      ].map((match) => [match[1], match]),
    )
    this.namespace = /\bnamespace\s+([\w\\]+)\s*;/.exec(this.text)?.[1] ?? ''
    for (const match of this.text.matchAll(
      /\buse\s+([\w\\]+)(?:\s+as\s+(\w+))?\s*;/g,
    )) {
      this.imports.set(
        match[2] ?? match[1].split('\\').at(-1)!,
        match[1].replace(/^\\/, ''),
      )
    }
  }

  className(name: string): string {
    if (name.startsWith('\\')) return name.slice(1)
    const [head, ...tail] = name.split('\\')
    return [
      this.imports.get(head) ??
        [this.namespace, head].filter(Boolean).join('\\'),
      ...tail,
    ].join('\\')
  }

  fail(offset: number, reason: string): never {
    throw new DeclarationError(position(this.path, this.text, offset), reason)
  }
}

class CatalogIndex {
  private readonly files = new Map<string, PhpSource>()

  constructor(private readonly root: string) {}

  private file(path: string): PhpSource {
    let file = this.files.get(path)
    if (!file) {
      file = new PhpSource(path, read(this.root, path))
      this.files.set(path, file)
    }
    return file
  }

  base(): Set<string> {
    return this.keys(
      this.file(BASE_CATALOG),
      /\bconst\s+(?:array\s+)?CATALOG\s*=\s*\[/,
    )
  }

  project(backend: string): Set<string> {
    const facade = this.file(`${backend}/Hilos.php`)
    let owner = facade
    let declaration = owner.constants.get('PAGE_CATALOG')
    const seen = new Set<PhpSource>()
    while (!declaration) {
      const parent = /\bclass\s+\w+\s+extends\s+([\w\\]+)/.exec(owner.text)
      if (!parent) return owner.fail(0, 'cannot read the PAGE_CATALOG provider')
      seen.add(owner)
      const ancestor = this.classFile(
        owner.className(parent[1]),
        owner,
        parent.index,
        facade,
      )
      if (seen.has(ancestor))
        return owner.fail(parent.index, 'cyclic PAGE_CATALOG inheritance')
      owner = ancestor
      declaration = owner.constants.get('PAGE_CATALOG')
    }
    const value = /^([\w\\]+)\s*::\s*class$/.exec(declaration[2].trim())
    if (!value)
      return owner.fail(
        declaration.index,
        'cannot read the PAGE_CATALOG provider',
      )
    const provider = this.classFile(
      owner.className(value[1]),
      owner,
      declaration.index,
      facade,
    )
    return this.keys(
      provider,
      /\bfunction\s+pages\s*\(\s*\)\s*(?::\s*array\s*)?\{\s*return\s*\[/,
      facade,
    )
  }

  private classFile(
    name: string,
    at: PhpSource,
    offset: number,
    facade?: PhpSource,
  ): PhpSource {
    const roots = [
      ...(facade ? [[facade.namespace, dirname(facade.path)]] : []),
      ['Hilos', 'framework/backend'],
    ]
    for (const [prefix, directory] of roots) {
      if (prefix && name.startsWith(prefix + '\\')) {
        const path = join(
          directory,
          name.slice(prefix.length + 1).replaceAll('\\', '/') + '.php',
        )
        if (existsSync(join(this.root, path))) return this.file(path)
        return at.fail(offset, `cannot find ${name} at ${path}`)
      }
    }
    return at.fail(offset, `cannot locate PHP class ${name}`)
  }

  private key(
    expression: string,
    at: PhpSource,
    offset: number,
    facade?: PhpSource,
    seen = new Set<string>(),
  ): string {
    const literal = /^(?:'([^'\\]*)'|"([^"$\\]*)")$/.exec(expression)
    if (literal) return literal[1] ?? literal[2]
    const reference = /^([\w\\]+)\s*::\s*(\w+)$/.exec(expression)
    if (reference) {
      const file =
        reference[1] === 'self'
          ? at
          : this.classFile(at.className(reference[1]), at, offset, facade)
      const declaration = file.constants.get(reference[2])
      const id = file.path + ':' + reference[2]
      if (declaration && !seen.has(id)) {
        seen.add(id)
        return this.key(
          declaration[2].trim(),
          file,
          declaration.index,
          facade,
          seen,
        )
      }
    }
    return at.fail(offset, `cannot resolve PageCatalog key ${expression}`)
  }

  private keys(
    file: PhpSource,
    declaration: RegExp,
    facade?: PhpSource,
  ): Set<string> {
    const start = declaration.exec(file.text)
    if (!start)
      return file.fail(
        Math.max(
          0,
          file.text.search(/\b(?:function\s+pages|const\s+array\s+CATALOG)\b/),
        ),
        'cannot read the PageCatalog array declaration',
      )
    const keys = new Set<string>()
    const tokens = /'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|=>|[[\](){},]/g
    tokens.lastIndex = start.index + start[0].length
    let keyStart = tokens.lastIndex
    let readingKey = true
    let depth = 0
    for (
      let match = tokens.exec(file.text);
      match;
      match = tokens.exec(file.text)
    ) {
      const token = match[0]
      if (depth === 0 && readingKey && (token === '=>' || token === ']')) {
        const expression = file.text.slice(keyStart, match.index).trim()
        if (token === '=>') {
          const offset = file.text.indexOf(expression, keyStart)
          keys.add(this.key(expression, file, offset, facade))
          readingKey = false
        } else if (expression) {
          file.fail(keyStart, 'cannot read an entry in the PageCatalog array')
        }
      }
      if (depth === 0 && token === ']') {
        if (!/^\s*;/.test(file.text.slice(tokens.lastIndex)))
          file.fail(
            match.index,
            'cannot read the rest of the PageCatalog declaration',
          )
        return keys
      }
      if (depth === 0 && token === ',') {
        if (readingKey)
          file.fail(keyStart, 'cannot read an entry in the PageCatalog array')
        keyStart = tokens.lastIndex
        readingKey = true
      }
      if (['[', '(', '{'].includes(token)) depth++
      if ([']', ')', '}'].includes(token)) depth--
    }
    return file.fail(start.index, 'unterminated PageCatalog array')
  }
}

function field(
  object: ts.Node | undefined,
  name: string,
): ts.Expression | undefined {
  if (!object || !ts.isObjectLiteralExpression(object)) return undefined
  for (const prop of object.properties) {
    if (
      (ts.isPropertyAssignment(prop) ||
        ts.isShorthandPropertyAssignment(prop)) &&
      prop.name.getText().replace(/^['"]|['"]$/g, '') === name
    )
      return ts.isPropertyAssignment(prop) ? prop.initializer : prop.name
  }
  return undefined
}

interface External {
  module: string
  name: string
}
type Target = ts.Node | External
type ComponentVisitor = (
  target: Target,
  at: Site,
  crumbs: boolean,
  pages?: Target,
) => void

function sdk(
  target: Target | undefined,
  layer: Layer | 'core',
  name: string,
): boolean {
  return (
    !!target &&
    'module' in target &&
    target.name === name &&
    [`@hilos/${layer}`, `@hilos/${layer}/base`].includes(target.module)
  )
}

// Bind the project's sources as one TypeScript program so a selected export,
// local alias or child component has the same identity across files. The SDK
// is a boundary: only the public import name matters, never its rendering code.
class ProjectViews {
  private readonly program: ts.Program
  private readonly checker: ts.TypeChecker
  private readonly entries: ts.SourceFile[]

  constructor(
    private readonly root: string,
    private readonly layer: Layer,
    paths: string[],
    private readonly frameworkKeys: ReadonlyMap<string, string>,
  ) {
    const options: ts.CompilerOptions = {
      noLib: true,
      types: [],
      allowNonTsExtensions: true,
      target: ts.ScriptTarget.Latest,
      module: ts.ModuleKind.ESNext,
      jsx: ts.JsxEmit.Preserve,
    }
    const host = ts.createCompilerHost(options)
    host.getCurrentDirectory = () => root
    host.getSourceFile = (name) => {
      const path = relative(root, name)
      if (!existsSync(name)) return undefined
      const file = moduleSource(root, path)
      if (!path.endsWith('.vue') || file.statements.some(ts.isExportAssignment))
        return file
      return ts.createSourceFile(
        path,
        file.text + '\nexport default {}',
        ts.ScriptTarget.Latest,
        true,
      )
    }
    host.resolveModuleNames = (names, containingFile) =>
      names.map((specifier) => {
        if (!specifier.startsWith('.')) return undefined
        const target = resolveModule(
          root,
          relative(root, containingFile),
          specifier,
        )
        return target
          ? {
              resolvedFileName: join(root, target),
              extension: target.endsWith('.tsx')
                ? ts.Extension.Tsx
                : ts.Extension.Ts,
            }
          : undefined
      })
    const entries = paths.map((path) => join(root, path))
    this.program = ts.createProgram(entries, options, host)
    this.checker = this.program.getTypeChecker()
    this.entries = entries.map((path) => this.program.getSourceFile(path)!)
  }

  private path(file: ts.SourceFile): string {
    return relative(this.root, file.fileName)
  }

  private at(node: ts.Node): Site {
    const file = node.getSourceFile()
    return { ...site(file, node), path: this.path(file) }
  }

  private fail(node: ts.Node, reason: string): never {
    throw new DeclarationError(this.at(node), `${this.layer}: ${reason}`)
  }

  private target(symbol: ts.Symbol | undefined): Target | undefined {
    const seen = new Set<ts.Symbol>()
    while (symbol && !seen.has(symbol)) {
      seen.add(symbol)
      const node = symbol.valueDeclaration ?? symbol.declarations?.[0]
      if (!node) return undefined
      if (!(symbol.flags & ts.SymbolFlags.Alias)) return node
      let owner: ts.Node | undefined = node
      while (
        owner &&
        !ts.isImportDeclaration(owner) &&
        !ts.isExportDeclaration(owner)
      )
        owner = owner.parent
      if (
        owner?.moduleSpecifier &&
        ts.isStringLiteral(owner.moduleSpecifier) &&
        !owner.moduleSpecifier.text.startsWith('.')
      ) {
        const name =
          ts.isImportSpecifier(node) || ts.isExportSpecifier(node)
            ? (node.propertyName ?? node.name).text
            : ts.isNamespaceImport(node)
              ? '*'
              : 'default'
        return { module: owner.moduleSpecifier.text, name }
      }
      symbol = this.checker.getImmediateAliasedSymbol(symbol)
      if (
        !symbol?.declarations?.length &&
        owner?.moduleSpecifier &&
        ts.isStringLiteral(owner.moduleSpecifier)
      )
        return this.fail(
          node,
          `cannot resolve ${node.getText()} from ${owner.moduleSpecifier.text}`,
        )
    }
    return undefined
  }

  private expression(
    node: ts.Expression,
    seen = new Set<ts.Node>(),
  ): Target | undefined {
    node = unwrap(node)
    if (seen.has(node)) return undefined
    seen.add(node)
    if (ts.isPropertyAccessExpression(node)) {
      const owner = this.expression(node.expression, seen)
      if (owner && 'module' in owner && owner.name === '*')
        return { ...owner, name: node.name.text }
    }
    if (!ts.isIdentifier(node) && !ts.isPropertyAccessExpression(node))
      return node
    const symbol = ts.isShorthandPropertyAssignment(node.parent)
      ? this.checker.getShorthandAssignmentValueSymbol(node.parent)
      : this.checker.getSymbolAtLocation(
          ts.isPropertyAccessExpression(node) ? node.name : node,
        )
    return this.binding(symbol, seen)
  }

  private binding(
    symbol: ts.Symbol | undefined,
    seen = new Set<ts.Node>(),
  ): Target | undefined {
    const target = this.target(symbol)
    if (
      target &&
      !('module' in target) &&
      ts.isVariableDeclaration(target) &&
      target.initializer
    )
      return this.expression(target.initializer, seen)
    return target
  }

  private named(name: string, location: ts.Node): Target | undefined {
    const symbol = this.checker.resolveName(
      name,
      location,
      ts.SymbolFlags.Value | ts.SymbolFlags.Alias,
      false,
    )
    return this.binding(symbol)
  }

  private exported(file: ts.SourceFile, name: string): Target | undefined {
    const module = this.checker.getSymbolAtLocation(file)
    if (!module) return undefined
    const symbol = this.checker
      .getExportsOfModule(module)
      .find((item) => item.name === name)
    return this.binding(symbol)
  }

  private key(name: ts.PropertyName): string {
    if (ts.isIdentifier(name) || ts.isStringLiteralLike(name)) return name.text
    if (ts.isComputedPropertyName(name)) {
      const value = unwrap(name.expression)
      if (
        ts.isPropertyAccessExpression(value) &&
        sdk(this.expression(value.expression), 'core', 'HilosPages')
      ) {
        const key = this.frameworkKeys.get(value.name.text)
        if (key !== undefined) return key
      }
      const type = this.checker.getTypeAtLocation(value)
      if (type.isStringLiteral()) return type.value
      const target = this.expression(value)
      if (target && !('module' in target) && ts.isStringLiteralLike(target))
        return target.text
    }
    return this.fail(name, `cannot read registered page key ${name.getText()}`)
  }

  private view(node: ts.Expression): Target {
    const value = this.expression(node)
    if (!value)
      return this.fail(node, `cannot resolve registered view ${node.getText()}`)
    if ('module' in value) return value
    if (!ts.isCallExpression(value)) {
      if (
        ts.isClassDeclaration(value) ||
        ts.isFunctionDeclaration(value) ||
        ts.isFunctionExpression(value) ||
        ts.isArrowFunction(value) ||
        ts.isExportAssignment(value) ||
        this.path(value.getSourceFile()).endsWith('.vue')
      )
        return value
      return this.fail(node, `cannot resolve registered view ${node.getText()}`)
    }
    const loader = value.arguments[0]
    const reference =
      sdk(this.expression(value.expression), 'core', 'lazyPage') &&
      loader &&
      ts.isArrowFunction(loader) &&
      namedDynamicImport(loader.body)
    if (reference) {
      if (!reference.specifier.startsWith('.'))
        return { module: reference.specifier, name: reference.name }
      const path = resolveModule(
        this.root,
        this.path(value.getSourceFile()),
        reference.specifier,
      )
      const file = path
        ? this.program.getSourceFile(join(this.root, path))
        : undefined
      const target = file && this.exported(file, reference.name)
      if (target) return target
    }
    return this.fail(
      value,
      `cannot resolve the page view from ${value.getText().replace(/\s+/g, ' ')}`,
    )
  }

  check(keys: Set<string>, found: Set<string>, reported: Set<string>): void {
    const bindings = new Map<string, ts.Expression>()
    const inspect = (
      registry: ts.Node,
      ancestors = new Set<ts.Node>(),
    ): void => {
      if (ancestors.has(registry))
        return this.fail(registry, 'cyclic page registry spread')
      const seen = new Set(ancestors).add(registry)
      if (!ts.isObjectLiteralExpression(registry))
        this.fail(registry, 'cannot read the project page registry')
      for (const entry of registry.properties) {
        try {
          if (ts.isSpreadAssignment(entry)) {
            const spread = this.expression(entry.expression)
            if (
              spread &&
              !('module' in spread) &&
              ts.isCallExpression(spread)
            ) {
              const factory = this.expression(spread.expression)
              if (
                factory &&
                'module' in factory &&
                factory.name === 'hilosAdminViews' &&
                factory.module === `@hilos/${this.layer}/admin-views`
              )
                continue
            }
            if (!spread || 'module' in spread)
              this.fail(
                entry,
                'cannot resolve the project page registry spread',
              )
            inspect(spread, seen)
            continue
          }
          if (
            !ts.isPropertyAssignment(entry) &&
            !ts.isShorthandPropertyAssignment(entry)
          )
            this.fail(entry, 'cannot read the registered page view')
          bindings.set(
            this.key(entry.name),
            ts.isPropertyAssignment(entry) ? entry.initializer : entry.name,
          )
        } catch (error) {
          collect(found, error)
        }
      }
    }
    const registries: ts.Node[] = []
    for (const file of this.entries) {
      const owners =
        this.layer === 'angular'
          ? file.statements
              .filter(ts.isClassDeclaration)
              .filter((node) => this.metadata(node))
          : [file]
      for (const owner of owners) {
        try {
          this.components(owner, (target, at, _crumbs, pages) => {
            if (!sdk(target, this.layer, 'HilosView')) return
            if (!pages || 'module' in pages)
              throw new DeclarationError(
                at,
                `${this.layer}: cannot resolve the project page registry`,
              )
            registries.push(pages)
          })
        } catch (error) {
          collect(found, error)
        }
      }
    }
    for (const registry of registries) {
      bindings.clear()
      inspect(registry)
      for (const [key, expression] of bindings) {
        try {
          const view = this.view(expression)
          const at = this.breadcrumb(view, new Set())
          if (!at || keys.has(key) || reported.has(key)) continue
          found.add(
            report(
              at,
              `${this.layer} page '${key}' supplies crumbs; declare '${key}' in PageCatalog`,
            ),
          )
          reported.add(key)
        } catch (error) {
          collect(found, error)
        }
      }
    }
  }

  private breadcrumb(target: Target, seen: Set<ts.Node>): Site | undefined {
    if ('module' in target || seen.has(target)) return undefined
    seen.add(target)
    let result: Site | undefined
    this.components(target, (child, at, crumbs) => {
      if (!result)
        result =
          sdk(child, this.layer, 'HilosBreadcrumb') && crumbs
            ? at
            : this.breadcrumb(child, seen)
    })
    return result
  }

  private components(node: ts.Node, visit: ComponentVisitor): void {
    const file = node.getSourceFile()
    const path = this.path(file)
    if (path.endsWith('.vue')) {
      const markup = read(this.root, path)
      const options = file.statements.find(ts.isExportAssignment)?.expression
      const registrations = field(
        options && ts.isCallExpression(options)
          ? options.arguments[0]
          : options,
        'components',
      )
      this.template(
        path,
        markup,
        0,
        node,
        (tag) => {
          if (vueParser.isNativeTag?.(tag)) return undefined
          const parts = tag.split('.')
          if (parts.length === 2) {
            const [namespace, member] = parts
            const target = this.named(namespace, file)
            if (target && 'module' in target && target.name === '*')
              return { ...target, name: member }
            if (target && !('module' in target) && ts.isSourceFile(target))
              return this.exported(target, member)
          }
          const pascal = tag.replace(
            /(^|-)([a-z])/g,
            (_, _dash: string, letter: string) => letter.toUpperCase(),
          )
          const alias =
            field(registrations, tag) ?? field(registrations, pascal)
          return alias
            ? this.expression(alias)
            : (this.named(tag, file) ?? this.named(pascal, file))
        },
        visit,
      )
      return
    }
    if (this.layer === 'angular') return this.angular(node, visit)
    const walk = (child: ts.Node): void => {
      // A local component contributes when its JSX tag selects it.
      if (
        child !== node &&
        !ts.isSourceFile(node) &&
        (ts.isFunctionDeclaration(child) ||
          (ts.isVariableDeclaration(child) &&
            child.initializer &&
            ts.isArrowFunction(child.initializer)))
      )
        return
      if (
        (ts.isJsxSelfClosingElement(child) || ts.isJsxOpeningElement(child)) &&
        !ts.isJsxNamespacedName(child.tagName)
      ) {
        const target = this.expression(child.tagName)
        if (target) {
          const attrs = child.attributes.properties.filter(ts.isJsxAttribute)
          const pages = attrs.find(
            (attr) => attr.name.getText() === 'pages',
          )?.initializer
          visit(
            target,
            this.at(child),
            sdk(target, 'react', 'HilosBreadcrumb') &&
              this.suppliesCrumbs(child.attributes),
            pages && ts.isJsxExpression(pages) && pages.expression
              ? this.expression(pages.expression)
              : undefined,
          )
        }
      }
      ts.forEachChild(child, walk)
    }
    walk(node)
  }

  private suppliesCrumbs(attributes: ts.JsxAttributes): boolean {
    return attributes.properties.some((attr) => {
      if (ts.isJsxAttribute(attr)) return attr.name.getText() === 'crumbs'
      const props = this.expression(attr.expression)
      return !!(props && !('module' in props) && field(props, 'crumbs'))
    })
  }

  private metadata(node: ts.Node): ts.Expression | undefined {
    if (!ts.isClassDeclaration(node)) return undefined
    for (const decorator of ts.getDecorators(node) ?? []) {
      const call = decorator.expression
      if (!ts.isCallExpression(call)) continue
      const target = this.expression(call.expression)
      if (
        target &&
        'module' in target &&
        target.module === '@angular/core' &&
        target.name === 'Component'
      )
        return call.arguments[0]
    }
    return undefined
  }

  private angular(node: ts.Node, visit: ComponentVisitor): void {
    const metadata = this.metadata(node)
    if (!metadata)
      return this.fail(node, 'cannot read the registered @Component')
    const children = new Map<string, Target>()
    const seen = new Set<ts.Node>()
    const register = (item: ts.Expression): void => {
      const child = this.expression(item)
      if (!child) return
      if (!('module' in child) && ts.isArrayLiteralExpression(child)) {
        if (seen.has(child)) return
        seen.add(child)
        for (const entry of child.elements)
          register(ts.isSpreadElement(entry) ? entry.expression : entry)
      } else if (sdk(child, 'angular', 'HilosView'))
        children.set('hilos-view', child)
      else if (sdk(child, 'angular', 'HilosBreadcrumb'))
        children.set('hilos-breadcrumb', child)
      else if (!('module' in child)) {
        const selector = field(this.metadata(child), 'selector')
        if (selector && ts.isStringLiteralLike(selector))
          children.set(selector.text, child)
      }
    }
    const imports = field(metadata, 'imports')
    if (imports) register(imports)
    const path = this.path(node.getSourceFile())
    const inline = field(metadata, 'template')
    if (inline && ts.isStringLiteralLike(inline)) {
      const offset = inline.getStart() + 1
      return this.template(
        path,
        node.getSourceFile().text.slice(offset, inline.end - 1),
        offset,
        node,
        (name) => children.get(name),
        visit,
      )
    }
    const url = field(metadata, 'templateUrl')
    if (!url || !ts.isStringLiteralLike(url))
      return this.fail(
        metadata,
        'cannot read the component template or templateUrl',
      )
    const external = join(dirname(path), url.text)
    return this.template(
      external,
      read(this.root, external),
      0,
      node,
      (name) => children.get(name),
      visit,
    )
  }

  private template(
    path: string,
    markup: string,
    offset: number,
    owner: ts.Node,
    binding: (tag: string) => Target | undefined,
    visit: ComponentVisitor,
  ): void {
    const templates = readTemplates(
      this.layer === 'vue' ? path : 'template.html',
      markup,
      false,
    )
    for (const template of templates)
      visitElements(template.nodes, (element) => {
        const target = binding(element.name)
        if (!target) return
        const name = element.attributes
          .find((attr) =>
            ['v-bind:pages', '[pages]', 'bind-pages'].includes(attr.name),
          )
          ?.value.trim()
        let pages: Target | undefined
        if (name && sdk(target, this.layer, 'HilosView')) {
          const member =
            ts.isClassDeclaration(owner) &&
            owner.members.find(
              (member) =>
                ts.isPropertyDeclaration(member) &&
                member.name.getText() === name,
            )
          pages =
            member && ts.isPropertyDeclaration(member) && member.initializer
              ? this.expression(member.initializer)
              : this.named(name, owner.getSourceFile())
        }
        const crumbs = element.attributes.some((attr) =>
          ['crumbs', 'v-bind:crumbs', '[crumbs]', 'bind-crumbs'].includes(
            attr.name,
          ),
        )
        visit(
          target,
          position(
            path,
            offset ? owner.getSourceFile().text : markup,
            offset + element.offset,
          ),
          crumbs,
          pages,
        )
      })
  }
}

function collect(found: Set<string>, error: unknown): void {
  if (!(error instanceof DeclarationError)) throw error
  found.add(error.message)
}

/** Check each registered project view against the catalog selected by its own facade. */
export function checkRepository(root: string): string[] {
  const found = new Set<string>()
  const catalogs = new CatalogIndex(root)
  try {
    const base = catalogs.base()
    const frameworkKeys = new Map(
      readPages(source(root, KEYS_PATH)).map(({ name, key }) => [name, key]),
    )
    for (const project of readdirSync(join(root, 'demo'), {
      withFileTypes: true,
    })) {
      if (!project.isDirectory()) continue
      const directory = join('demo', project.name)
      const src = join(directory, 'frontend/src')
      const layers = new Map<Layer, string[]>()
      for (const absolute of filesUnder(join(root, src))) {
        const path = relative(root, absolute)
        const layer = path.endsWith('.vue')
          ? 'vue'
          : path.endsWith('.tsx')
            ? 'react'
            : 'angular'
        // A project may place its outlet in a child of App or move App itself.
        if (
          path !== join(src, ENTRIES[layer]) &&
          !/\bHilosView\b/.test(readFileSync(absolute, 'utf8'))
        )
          continue
        const paths = layers.get(layer) ?? []
        paths.push(path)
        layers.set(layer, paths)
      }
      if (!layers.size) continue
      try {
        const keys = new Set([
          ...base,
          ...catalogs.project(join(directory, 'backend')),
        ])
        const reported = new Set<string>()
        for (const [layer, paths] of layers)
          new ProjectViews(root, layer, paths, frameworkKeys).check(
            keys,
            found,
            reported,
          )
      } catch (error) {
        collect(found, error)
      }
    }
  } catch (error) {
    collect(found, error)
  }
  return [...found].sort()
}
