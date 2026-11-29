import { readFileSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'

const LTR_PREFIX = ':where(:root:not([dir=rtl])) '
const RTL_PREFIX = ':where(:root[dir=rtl]) '
const GROUP_RULE = /^@(?:media|supports|container|layer)(?![\w-])/i
const CSS_ESCAPE = /\\(?:[\da-fA-F]{1,6}(?:\r\n|[\t\n\f\r ])?|[^\n\f\r])/g
const CSS_NAME = new RegExp(
  String.raw`(?:[-\w\u0080-\uffff]|${CSS_ESCAPE.source})+`,
)
const LEADING_NAME = new RegExp(
  String.raw`^(:|\[[\t\n\f\r ]*)?(${CSS_NAME.source})`,
)

// Strings, comments, and CSS escapes can contain punctuation of their own.
const CSS_TOKEN = new RegExp(
  String.raw`"(?:(?:\\[\s\S])|[^"\\])*"|'(?:(?:\\[\s\S])|[^'\\])*'|\/\*[\s\S]*?\*\/|\/\*|${CSS_ESCAPE.source}|[{}()[\];,"']`,
  'g',
)
const SELECTOR_TOKEN = new RegExp(
  String.raw`(::?)?(${CSS_NAME.source})|${CSS_TOKEN.source}|[\t\n\f\r ]+|[>+~]|\|\|`,
  'g',
)
const CLOSING_TOKEN = { '{': '}', '(': ')', '[': ']' }
const COMBINATOR = /^(?:[\t\n\f\r >+~]|\|\|)/

/** @typedef {{ selector: string, layer: number }} Context */
/** @typedef {{ selector: string, body: string | null }} Rule */
/** @typedef {(Context & { children: CssNode[] }) | Rule} CssNode */
/** @typedef {Rule & { key: string, contexts: Context[] }} OrderedRule */

/**
 * @param {string} css Stylesheet as it was shipped
 * @returns {{ css: string, banner: string }} CSS without comments and its first license banner
 */
function stripComments(css) {
  let banner = ''
  const source = css.replace(CSS_TOKEN, (token) => {
    if (token === '/*' || token === '"' || token === "'") {
      throw new Error('Unclosed CSS comment or string')
    }
    if (!token.startsWith('/*')) return token

    if (!banner && token.startsWith('/*!')) {
      const text = token
        .slice(3, -2)
        .split('\n')
        .map((line) => line.trim().replace(/^\*\s*/, ''))
        .filter(Boolean)
        .join(' ')
      banner = `/*! ${text} */`
    }
    return ''
  })
  return { css: source, banner }
}

/**
 * Yields tokens at the list's own depth and validates all nested brackets.
 *
 * @param {string} css Comment-free stylesheet fragment
 * @param {RegExp} pattern Token pattern for the fragment
 */
function* topLevelTokens(css, pattern = CSS_TOKEN) {
  const closing = []
  for (const match of css.matchAll(pattern)) {
    const token = match[0]
    if (Object.hasOwn(CLOSING_TOKEN, token)) {
      if (closing.length === 0) yield match
      closing.push(CLOSING_TOKEN[token])
    } else if (token === '}' || token === ')' || token === ']') {
      if (closing.pop() !== token) throw new Error('Unbalanced CSS brackets')
      if (closing.length === 0) yield match
    } else if (closing.length === 0) {
      yield match
    }
  }
  if (closing.length) throw new Error('Unbalanced CSS brackets')
}

/**
 * @param {string} selector Selector text with possible surrounding CSS whitespace
 * @returns {string} Selector without whitespace outside its tokens
 */
function trimSelector(selector) {
  const start = selector.replace(/^[\t\n\f\r ]+/, '')
  let end = start.search(/[\t\n\f\r ]+$/)
  if (end === -1) return start

  // Trailing whitespace can belong to a simple escape or terminate a hex escape.
  for (const { 0: escape, index } of start.matchAll(CSS_ESCAPE)) {
    end = Math.max(end, index + escape.length)
  }
  return start.slice(0, end)
}

/**
 * Parses rule lists recursively. A style rule or an indivisible at-rule keeps
 * its complete body, including any declaration order and nested punctuation.
 *
 * @param {string} css Comment-free CSS rule list
 * @returns {CssNode[]} Rules and groups in source order
 */
function parseRules(css) {
  const rules = []
  let start = 0
  let selector = ''
  let anonymousLayers = 0
  for (const { 0: token, index } of topLevelTokens(css)) {
    if (token === '{') {
      selector = trimSelector(css.slice(start, index))
      if (!selector) throw new Error('Missing CSS rule selector')
      start = index + 1
    } else if (token === '}') {
      const body = css.slice(start, index)
      const children = GROUP_RULE.test(selector) ? parseRules(body) : []
      if (children.length) {
        // Each unnamed layer is a separate layer even when its prelude repeats.
        const layer = /^@layer$/i.test(selector) ? ++anonymousLayers : 0
        rules.push({ selector, layer, children })
      } else {
        rules.push({ selector, body })
      }
      start = index + 1
    } else if (token === ';') {
      const statement = css.slice(start, index).trim()
      if (statement.startsWith('@')) {
        rules.push({ selector: statement, body: null })
      } else if (statement) {
        throw new Error(`Unexpected CSS statement: ${statement}`)
      }
      start = index + 1
    }
  }
  if (css.slice(start).trim()) throw new Error('Incomplete CSS rule')
  return rules
}

/**
 * @param {CssNode[]} rules Parsed siblings at this depth
 * @param {Context[]} contexts Enclosing groups
 * @returns {Generator<OrderedRule>} Rules with their context paths and keys
 */
function* orderedRules(rules, contexts = []) {
  for (const rule of rules) {
    const { selector } = rule
    if ('children' in rule) {
      yield* orderedRules(rule.children, [
        ...contexts,
        { selector, layer: rule.layer },
      ])
    } else {
      yield { ...rule, key: JSON.stringify([contexts, selector]), contexts }
    }
  }
}

/**
 * @param {string} selector A selector list from one input rule
 * @returns {string[]} Selectors at this depth in source order
 */
function splitSelectors(selector) {
  const selectors = []
  let start = 0
  for (const { 0: token, index } of topLevelTokens(selector)) {
    if (token !== ',') continue
    selectors.push(trimSelector(selector.slice(start, index)))
    start = index + 1
  }
  selectors.push(trimSelector(selector.slice(start)))
  return selectors
}

/**
 * @param {string} name Raw CSS identifier
 * @returns {string} Decoded name for case-insensitive keyword comparisons
 */
function decodeCssName(name) {
  return name
    .replace(CSS_ESCAPE, (escape) => {
      const value = escape.slice(1)
      const codePoint = Number.parseInt(value, 16)
      if (Number.isNaN(codePoint)) return value
      if (
        codePoint === 0 ||
        codePoint > 0x10ffff ||
        (codePoint >= 0xd800 && codePoint <= 0xdfff)
      ) {
        return '\ufffd'
      }
      return String.fromCodePoint(codePoint)
    })
    .toLowerCase()
}

/**
 * @param {string} selector One trimmed selector
 * @returns {boolean} Whether it leads with html, :root, or a dir attribute
 */
function startsWithRoot(selector) {
  const match = LEADING_NAME.exec(selector)
  if (!match) return false

  const [, prefix, name] = match
  const decoded = decodeCssName(name)
  if (!prefix) return decoded === 'html'
  return decoded === (prefix === ':' ? 'root' : 'dir')
}

/**
 * Finds explicit root matches in positive selector branches. A selector with
 * a combinator requires an ancestor or sibling, which the document root lacks.
 *
 * @param {string} selector One trimmed selector
 * @returns {boolean} Whether it explicitly targets the root
 */
function selectsRoot(selector) {
  let found = startsWithRoot(selector)
  let functionEnd = -1
  let branchStart = -1
  for (const match of topLevelTokens(selector, SELECTOR_TOKEN)) {
    const [token, colon, name] = match
    const { index } = match
    if (COMBINATOR.test(token)) return false
    const pseudoClass = colon === ':' ? decodeCssName(name) : ''
    if (pseudoClass === 'is' || pseudoClass === 'where') {
      functionEnd = index + token.length
    } else if (token === '(') {
      branchStart = index === functionEnd ? index + 1 : -1
    } else if (token === ')' && branchStart !== -1) {
      found ||= splitSelectors(selector.slice(branchStart, index)).some(
        selectsRoot,
      )
    } else if (pseudoClass === 'root') {
      found = true
    }
  }
  return found
}

/**
 * @param {string} selector A selector list from one input rule
 * @param {string} prefix The direction guard, including the descendant space
 * @returns {string} The same list with each selector guarded
 */
function scopeSelectors(selector, prefix) {
  const selectors = splitSelectors(selector)
  if (selectors.some((part) => startsWithRoot(part) || selectsRoot(part))) {
    throw new Error(`Cannot scope a differing root selector: ${selector}`)
  }
  return selectors.map((part) => prefix + part).join(',')
}

/**
 * @param {OrderedRule} rule An ordered input rule
 * @param {string} prefix The guard for this rule's input direction
 */
function scopedRule(rule, prefix) {
  if (rule.selector.startsWith('@')) {
    throw new Error(`Cannot scope a differing at-rule: ${rule.selector}`)
  }
  return { ...rule, selector: scopeSelectors(rule.selector, prefix) }
}

/**
 * Aligns the rule lists by the longest common subsequence of context paths and
 * selectors, so projecting either direction keeps its original cascade order.
 *
 * @param {Array<{ key: string }>} ltr Ordered LTR rules
 * @param {Array<{ key: string }>} rtl Ordered RTL rules
 */
function commonSubsequenceLengths(ltr, rtl) {
  const lengths = Array.from(
    { length: ltr.length + 1 },
    () => new Uint32Array(rtl.length + 1),
  )
  for (let left = ltr.length - 1; left >= 0; left--) {
    for (let right = rtl.length - 1; right >= 0; right--) {
      lengths[left][right] =
        ltr[left].key === rtl[right].key
          ? 1 + lengths[left + 1][right + 1]
          : Math.max(lengths[left + 1][right], lengths[left][right + 1])
    }
  }
  return lengths
}

/**
 * @param {string} ltrCss Official LTR Bootstrap CSS
 * @param {string} rtlCss Official RTL Bootstrap CSS
 * @returns {string} Merged CSS with the LTR license banner, if present
 * @throws {Error} A rule cannot be scoped or an input is unbalanced
 */
export function mergeBootstrapDirections(ltrCss, rtlCss) {
  const { css, banner } = stripComments(ltrCss)
  const ltr = [...orderedRules(parseRules(css))]
  const rtl = [...orderedRules(parseRules(stripComments(rtlCss).css))]
  const lengths = commonSubsequenceLengths(ltr, rtl)
  const merged = []
  let left = 0
  let right = 0
  while (left < ltr.length || right < rtl.length) {
    const ltrRule = ltr[left]
    const rtlRule = rtl[right]
    if (ltrRule && rtlRule && ltrRule.key === rtlRule.key) {
      if (ltrRule.body === rtlRule.body) {
        merged.push(ltrRule)
      } else {
        merged.push(
          scopedRule(ltrRule, LTR_PREFIX),
          scopedRule(rtlRule, RTL_PREFIX),
        )
      }
      left++
      right++
    } else if (
      ltrRule &&
      (!rtlRule || lengths[left + 1][right] >= lengths[left][right + 1])
    ) {
      merged.push(scopedRule(ltrRule, LTR_PREFIX))
      left++
    } else {
      merged.push(scopedRule(rtlRule, RTL_PREFIX))
      right++
    }
  }

  const output = banner ? [banner, '\n'] : []
  let open = []
  for (const { contexts, selector, body } of merged) {
    let shared = 0
    while (
      shared < open.length &&
      shared < contexts.length &&
      open[shared].selector === contexts[shared].selector &&
      open[shared].layer === contexts[shared].layer
    ) {
      shared++
    }
    output.push('}'.repeat(open.length - shared))
    for (const context of contexts.slice(shared)) {
      output.push(context.selector, '{')
    }
    output.push(selector, body === null ? ';' : `{${body}}`)
    open = contexts
  }
  output.push('}'.repeat(open.length), '\n')
  return output.join('')
}

function main() {
  const require = createRequire(import.meta.url)
  const ltrCss = readFileSync(
    require.resolve('bootstrap/dist/css/bootstrap.min.css'),
    'utf8',
  )
  const rtlCss = readFileSync(
    require.resolve('bootstrap/dist/css/bootstrap.rtl.min.css'),
    'utf8',
  )
  const { version } = require('bootstrap/package.json')
  const css = mergeBootstrapDirections(ltrCss, rtlCss)
  if (!css.startsWith('/*! Bootstrap'))
    throw new Error('Missing Bootstrap license banner')

  const header = `/* Generated by framework/frontend/scripts/bootstrap-bidi.mjs from bootstrap ${version}: npm run bootstrap:bidi. Do not edit. */`
  const output = css.replace('\n', `\n${header}\n`)
  for (const view of ['vue', 'react', 'angular']) {
    writeFileSync(
      new globalThis.URL(
        `../${view}/src/bootstrap.bidi.min.css`,
        import.meta.url,
      ),
      output,
    )
  }
}

if (import.meta.main) main()
