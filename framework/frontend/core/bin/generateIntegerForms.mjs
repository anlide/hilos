import { readFileSync, writeFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import process from 'node:process'
import { fileURLToPath, URL } from 'node:url'

const root = fileURLToPath(new URL('../../../../', import.meta.url))
const fixture = 'framework/tests/Fixtures/I18n/plurals.json'
const release = '48.2.0'
const header = `// Generated from Unicode CLDR ${release} (${fixture}).
// Regenerate with node framework/frontend/core/bin/generateIntegerForms.mjs.`
const categories = ['zero', 'one', 'two', 'few', 'many', 'other']
const canonicalTag = /^[a-z]{2,3}(?:-[A-Z]{2})?$/
const manyAtMillions = new Set([
  'br',
  'ca',
  'es',
  'fr',
  'it',
  'lld',
  'pt',
  'pt-PT',
  'scn',
  'vec',
])
const millionCondition = [
  [
    [0, true, [[0, 0]]],
    [1_000_000, false, [[0, 0]]],
  ],
]

function readCardinalRules(source) {
  const cardinal = JSON.parse(source)?.supplemental?.['plurals-type-cardinal']
  if (!cardinal || typeof cardinal !== 'object' || Array.isArray(cardinal))
    throw new Error('Missing CLDR cardinal rules')

  // JSON.parse keeps the last value of a repeated key. Check keys in the
  // validated JSON text so that conflicting locale entries cannot disappear.
  const scopes = []
  for (const [token, keyText] of source.matchAll(
    /("(?:[^"\\]|\\.)*")\s*:|"(?:[^"\\]|\\.)*"|[{}[\]]/g,
  )) {
    if (token === '{') scopes.push(new Set())
    else if (token === '[') scopes.push(null)
    else if (token === '}' || token === ']') scopes.pop()
    else if (keyText) {
      const key = JSON.parse(keyText)
      const keys = scopes.at(-1)
      if (keys.has(key)) throw new Error(`Duplicate CLDR key: ${key}`)
      keys.add(key)
    }
  }

  return cardinal
}

function readRanges(text, separator, label) {
  return text.split(',').map((part) => {
    const [start, end = start] = part.trim().split(separator).map(Number)
    if (
      !Number.isSafeInteger(start) ||
      !Number.isSafeInteger(end) ||
      start > end
    )
      throw new Error(`Unsupported integer range for ${label}: ${part}`)
    return [start, end]
  })
}

function matchesRelation(n, [modulus, negated, ranges]) {
  const value = modulus === 0 ? n : n % modulus
  return (
    ranges.some(([start, end]) => start <= value && value <= end) !== negated
  )
}

function readRelation(text, label) {
  const match =
    /^([nivwftce])(?:\s*%\s*(\d+))?\s*(=|!=)\s*(\d+(?:\.\.\d+)?(?:\s*,\s*\d+(?:\.\.\d+)?)*)$/.exec(
      text,
    )
  if (!match)
    throw new Error(`Unsupported CLDR condition for ${label}: ${text}`)
  const [, operand, divisor, operator, rangeList] = match
  const modulus = divisor === undefined ? 0 : Number(divisor)
  if (
    divisor !== undefined &&
    (!Number.isSafeInteger(modulus) || modulus === 0)
  )
    throw new Error(`Unsupported CLDR modulus for ${label}: ${divisor}`)
  const relation = [
    modulus,
    operator === '!=',
    readRanges(rangeList, '..', label),
  ]
  // On ordinary integers, n and i both hold the magnitude and all other operands are zero.
  return operand === 'n' || operand === 'i'
    ? relation
    : matchesRelation(0, relation)
}

function readCondition(text, label) {
  return text.split(/\s+or\s+/).flatMap((alternative) => {
    const relations = alternative
      .split(/\s+and\s+/)
      .map((part) => readRelation(part, label))
    return relations.includes(false)
      ? []
      : [relations.filter((relation) => relation !== true)]
  })
}

function readIntegerExamples(text, label) {
  const examples = /@integer\s+([^@]*)/.exec(text)
  if (!examples) return []
  const plain = examples[1]
    .split(',')
    .map((part) => part.trim())
    .filter((part) => {
      // Compact notation has a nonzero exponent. The ellipsis is not an example.
      return part !== '…' && !/^\d+[ce]\d+(?:~\d+[ce]\d+)?$/.test(part)
    })
  if (plain.length === 0) return []
  if (plain.some((part) => !/^\d+(?:~\d+)?$/.test(part)))
    throw new Error(
      `Unsupported CLDR integer example for ${label}: ${examples[1].trim()}`,
    )
  return readRanges(plain.join(','), '~', label)
}

function readRules(tag, row) {
  if (!row || typeof row !== 'object' || Array.isArray(row))
    throw new Error(`Invalid CLDR rule set for ${tag}`)
  if (!Object.hasOwn(row, 'pluralRule-count-other'))
    throw new Error(`Missing CLDR other rule for ${tag}`)
  for (const key of Object.keys(row)) {
    if (!categories.some((category) => key === `pluralRule-count-${category}`))
      throw new Error(`Unsupported CLDR category for ${tag}: ${key}`)
  }
  return categories.flatMap((category) => {
    const key = `pluralRule-count-${category}`
    if (!Object.hasOwn(row, key)) return []
    const label = `${tag}/${category}`
    const text = row[key]
    if (typeof text !== 'string')
      throw new Error(`Invalid CLDR rule for ${label}`)
    const condition = text.split(/@(?:integer|decimal)\b/, 1)[0].trim()
    if ((category === 'other') !== (condition === ''))
      throw new Error(`Unexpected CLDR condition for ${label}: ${condition}`)
    return [
      {
        category,
        alternatives:
          category === 'other' ? [[]] : readCondition(condition, label),
        examples: readIntegerExamples(text, label),
      },
    ]
  })
}

function selectCategory(rules, n) {
  return rules.find(({ alternatives }) =>
    alternatives.some((relations) =>
      relations.every((relation) => matchesRelation(n, relation)),
    ),
  ).category
}

function gcd(a, b) {
  while (b !== 0) [a, b] = [b, a % b]
  return a
}

function witnessLimit(rules) {
  let prefix = 0
  let period = 1
  for (const { alternatives } of rules) {
    for (const relations of alternatives) {
      for (const [modulus, , ranges] of relations) {
        if (modulus === 0) {
          for (const [, end] of ranges) prefix = Math.max(prefix, end + 1)
        } else {
          period = (period / gcd(period, modulus)) * modulus
        }
      }
    }
  }
  // Beyond the last absolute bound, only residues can change the answer.
  // The prefix and one common period therefore cover every possible answer.
  const limit = prefix + period
  if (!Number.isSafeInteger(limit))
    throw new Error(
      'CLDR integer witness domain exceeds safe integer precision',
    )
  return limit
}

function integerRules(tag, sourceRules) {
  const omitMany = manyAtMillions.has(tag)
  if (
    omitMany &&
    JSON.stringify(
      sourceRules.find(({ category }) => category === 'many')?.alternatives,
    ) !== JSON.stringify(millionCondition)
  )
    throw new Error(`Unexpected CLDR million rule for ${tag}`)
  const rules = sourceRules.filter(
    ({ category }) => !omitMany || category !== 'many',
  )
  const limit = witnessLimit(rules)
  const reachable = new Set()
  for (let n = 0; n < limit && reachable.size < rules.length; n++)
    reachable.add(selectCategory(rules, n))

  const confirmed = new Set()
  for (const { category, examples } of sourceRules) {
    const expected = omitMany && category === 'many' ? 'other' : category
    for (const [start, end] of examples) {
      for (let n = start; n <= end; n++) {
        if (
          selectCategory(sourceRules, n) !== category ||
          selectCategory(rules, n) !== expected
        )
          throw new Error(
            `CLDR integer example disagrees with ${tag}/${category}: ${n}`,
          )
        confirmed.add(expected)
      }
    }
  }
  if ([...reachable].some((category) => !confirmed.has(category)))
    throw new Error(`Missing ordinary CLDR examples for ${tag}`)
  return rules.filter(({ category }) => reachable.has(category))
}

function sameSelection(left, right) {
  if (JSON.stringify(left) === JSON.stringify(right)) return true
  const limit = witnessLimit([...left, ...right])
  for (let n = 0; n < limit; n++) {
    if (selectCategory(left, n) !== selectCategory(right, n)) return false
  }
  return true
}

function groupRules(cardinal) {
  const groups = []
  const parsed = new Map()
  for (const tag of Object.keys(cardinal).sort()) {
    if (!canonicalTag.test(tag) && tag !== 'kok-Latn')
      throw new Error(`Unsupported CLDR tag: ${tag}`)
    const sourceRules = readRules(tag, cardinal[tag])
    const rules = integerRules(tag, sourceRules)
    parsed.set(tag, { sourceRules, rules })
    if (tag === 'kok-Latn') continue

    const available = rules.map(({ category }) => category)
    const selection = withFallback(rules)
    const group = groups.find(
      (candidate) =>
        candidate.categories.join() === available.join() &&
        sameSelection(candidate.selection, selection),
    )
    if (group) group.tags.push(tag)
    else groups.push({ tags: [tag], categories: available, selection })
  }
  if (
    parsed.has('kok-Latn') &&
    (!parsed.has('kok') ||
      !sameSelection(
        parsed.get('kok').sourceRules,
        parsed.get('kok-Latn').sourceRules,
      ))
  )
    throw new Error('Conflicting CLDR tags: kok and kok-Latn')
  if (
    parsed
      .get('und')
      ?.rules.map(({ category }) => category)
      .join() !== 'other'
  )
    throw new Error('Expected only the other form for CLDR tag und')
  return groups
}

function withFallback(rules) {
  // The last reachable category covers every value the earlier rules leave.
  return rules.map(({ category, alternatives }, index) => ({
    category,
    alternatives: index === rules.length - 1 ? [[]] : alternatives,
  }))
}

function quote(text) {
  return `'${text}'`
}

function list(values) {
  return `[${values.join(', ')}]`
}

function renderGroup(group, indent, field) {
  const selection = group.selection.slice(0, -1)
  const lines = [
    `${indent}${field('categories')}${list(group.categories.map(quote))},`,
  ]
  if (selection.length === 0) {
    lines.push(`${indent}${field('conditions')}[],`)
  } else {
    lines.push(`${indent}${field('conditions')}[`)
    for (const { category, alternatives } of selection) {
      lines.push(`${indent}  [${quote(category)}, [`)
      for (const relations of alternatives) {
        lines.push(`${indent}    [`)
        for (const [modulus, negated, ranges] of relations) {
          lines.push(
            `${indent}      ${list([modulus, negated, list(ranges.map(list))])},`,
          )
        }
        lines.push(`${indent}    ],`)
      }
      lines.push(`${indent}  ]],`)
    }
    lines.push(`${indent}],`)
  }
  lines.push(`${indent}${field('fallback')}${quote(group.categories.at(-1))},`)
  return lines.join('\n')
}

function renderPhp(groups) {
  const tags = groups
    .flatMap(({ tags }, index) =>
      tags.map((tag) => `        ${quote(tag)} => ${index},`),
    )
    .join('\n')
  const entries = groups
    .map(
      (group) =>
        `        [\n${renderGroup(group, '            ', (field) => `self::${field.toUpperCase()} => `)}\n        ],`,
    )
    .join('\n')
  return `<?php

declare(strict_types=1);

namespace Hilos\\I18n\\Catalog;

${header}
final class IntegerFormRules
{
    private const string CATEGORIES = 'categories';
    private const string CONDITIONS = 'conditions';
    private const string FALLBACK = 'fallback';

    private const array GROUP_BY_TAG = [
${tags}
    ];

    // Conditions contain alternatives of ANDed [modulus, negated, ranges] relations.
    private const array GROUPS = [
${entries}
    ];

    /**
     * @param string $tag Canonical language tag
     * @return int|null Group for an exact match
     */
    public static function groupForTag(string $tag): ?int
    {
        return self::GROUP_BY_TAG[$tag] ?? null;
    }

    /**
     * @param int $group Group returned by groupForTag()
     * @return list<string> Reachable integer categories in CLDR order
     */
    public static function categories(int $group): array
    {
        return self::GROUPS[$group][self::CATEGORIES];
    }

    /**
     * @param int $group Group returned by groupForTag()
     * @param int $count Signed integer count
     * @return string Category for the magnitude of the count
     */
    public static function select(int $group, int $count): string
    {
        $rule = self::GROUPS[$group];
        foreach ($rule[self::CONDITIONS] as [$category, $alternatives]) {
            foreach ($alternatives as $relations) {
                foreach ($relations as [$modulus, $negated, $ranges]) {
                    $value = $modulus === 0 ? abs($count) : abs($count % $modulus);
                    $inside = false;
                    foreach ($ranges as [$start, $end]) {
                        if ($start <= $value && $value <= $end) {
                            $inside = true;
                            break;
                        }
                    }
                    if ($inside === $negated) {
                        continue 2;
                    }
                }
                return $category;
            }
        }
        return $rule[self::FALLBACK];
    }
}
`
}

function renderTypescript(groups) {
  const tags = groups
    .flatMap(({ tags }, index) =>
      tags.map((tag) => `  ${tag.includes('-') ? quote(tag) : tag}: ${index},`),
    )
    .join('\n')
  const entries = groups
    .map(
      (group) =>
        `  {\n${renderGroup(group, '    ', (field) => `${field}: `)}\n  },`,
    )
    .join('\n')
  return `${header}

export type IntegerFormCategory =
  ${categories.map(quote).join(' | ')}

type Relation = readonly [
  modulus: number,
  negated: boolean,
  ranges: readonly (readonly [number, number])[],
]

interface Rule {
  readonly categories: readonly IntegerFormCategory[]
  readonly conditions: readonly (readonly [
    IntegerFormCategory,
    readonly (readonly Relation[])[],
  ])[]
  readonly fallback: IntegerFormCategory
}

const groupByTag: Readonly<Record<string, number>> = {
${tags}
}

// Keep the generator's layout of one relation per line.
// prettier-ignore
const groups: readonly Rule[] = [
${entries}
]

export function integerFormGroupForTag(tag: string): number | undefined {
  return Object.hasOwn(groupByTag, tag) ? groupByTag[tag] : undefined
}

export function integerFormCategoriesForGroup(
  group: number,
): readonly IntegerFormCategory[] {
  return groups[group].categories
}

function matchesRelation(
  n: number,
  [modulus, negated, ranges]: Relation,
): boolean {
  const value = modulus === 0 ? n : n % modulus
  return (
    ranges.some(([start, end]) => start <= value && value <= end) !== negated
  )
}

export function selectIntegerFormForGroup(
  group: number,
  count: number,
): IntegerFormCategory {
  const rule = groups[group]
  const n = Math.abs(count)
  for (const [category, alternatives] of rule.conditions) {
    if (
      alternatives.some((relations) =>
        relations.every((relation) => matchesRelation(n, relation)),
      )
    )
      return category
  }
  return rule.fallback
}
`
}

export function generateIntegerForms(source) {
  const groups = groupRules(readCardinalRules(source))
  return {
    groups,
    php: renderPhp(groups),
    typescript: renderTypescript(groups),
  }
}

export function writeIntegerForms({ sourcePath, phpPath, typescriptPath }) {
  const { php, typescript } = generateIntegerForms(
    readFileSync(sourcePath, 'utf8'),
  )
  writeFileSync(phpPath, php)
  writeFileSync(typescriptPath, typescript)
}

if (
  process.argv[1] &&
  resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
  writeIntegerForms({
    sourcePath: join(root, fixture),
    phpPath: join(root, 'framework/backend/I18n/Catalog/IntegerFormRules.php'),
    typescriptPath: join(
      root,
      'framework/frontend/core/src/language/integerFormRules.ts',
    ),
  })
}
