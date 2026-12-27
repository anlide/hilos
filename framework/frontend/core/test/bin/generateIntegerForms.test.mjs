import { Buffer } from 'node:buffer'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { URL } from 'node:url'
import { expect, it } from 'vitest'
import {
  generateIntegerForms,
  writeIntegerForms,
} from '../../bin/generateIntegerForms.mjs'
import {
  integerFormCategoriesForGroup,
  integerFormGroupForTag,
  selectIntegerFormForGroup,
} from '../../src/language/integerFormRules.js'

const fixture = new URL(
  '../../../../tests/Fixtures/I18n/plurals.json',
  import.meta.url,
)
const phpOutput = new URL(
  '../../../../backend/I18n/Catalog/IntegerFormRules.php',
  import.meta.url,
)
const typescriptOutput = new URL(
  '../../src/language/integerFormRules.ts',
  import.meta.url,
)
const categoryOrder = ['zero', 'one', 'two', 'few', 'many', 'other']
const millionManyTags = new Set([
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

function ordinaryIntegerSamples(rule) {
  const integerSection = rule.match(/@integer ([^@]+)/)?.[1] ?? ''
  return integerSection.matchAll(/(?:^|,)\s*(\d+)(?:~(\d+))?\s*(?=,|$)/g)
}

it('reproduces both checked-in tables and matches CLDR integer samples', () => {
  const source = readFileSync(fixture, 'utf8')
  const { groups, php, typescript } = generateIntegerForms(source)
  expect(Buffer.from(php), phpOutput.pathname).toEqual(readFileSync(phpOutput))
  expect(Buffer.from(typescript), typescriptOutput.pathname).toEqual(
    readFileSync(typescriptOutput),
  )

  const cardinal = JSON.parse(source).supplemental['plurals-type-cardinal']
  const tags = Object.keys(cardinal).filter((tag) => tag !== 'kok-Latn')
  expect(groups).toHaveLength(26)
  expect(groups.flatMap((group) => group.tags).sort()).toEqual(tags.sort())
  expect(integerFormGroupForTag('kok-Latn')).toBeUndefined()

  for (const [tag, rules] of Object.entries(cardinal)) {
    const lookupTag = tag === 'kok-Latn' ? 'kok' : tag
    const group = integerFormGroupForTag(lookupTag)
    expect(groups[group]?.tags, tag).toContain(lookupTag)

    const expectedCategories = new Set()
    for (const [key, rule] of Object.entries(rules)) {
      const category = key.slice('pluralRule-count-'.length)
      const expected =
        category === 'many' && millionManyTags.has(tag) ? 'other' : category
      for (const [, start, end = start] of ordinaryIntegerSamples(rule)) {
        expectedCategories.add(expected)
        for (let count = Number(start); count <= Number(end); count++) {
          expect(
            selectIntegerFormForGroup(group, count),
            `${tag}/${count}`,
          ).toBe(expected)
        }
      }
    }

    expect(groups[group].categories, tag).toEqual(
      categoryOrder.filter((category) => expectedCategories.has(category)),
    )
    expect(integerFormCategoriesForGroup(group), tag).toEqual(
      groups[group].categories,
    )
  }

  for (const tag of millionManyTags) {
    const group = integerFormGroupForTag(tag)
    expect(selectIntegerFormForGroup(group, 1_000_000), tag).toBe('other')
    expect(selectIntegerFormForGroup(group, 2_000_000), tag).toBe('other')
  }
  const cornish = integerFormGroupForTag('kw')
  expect(selectIntegerFormForGroup(cornish, 100_000)).toBe('two')
  expect(selectIntegerFormForGroup(cornish, 1_100_000)).toBe('two')
})

it('refuses an unfamiliar condition before writing either output', () => {
  const directory = mkdtempSync(join(tmpdir(), 'hilos-integer-forms-'))
  try {
    const sourcePath = join(directory, 'plurals.json')
    const phpPath = join(directory, 'IntegerFormRules.php')
    const typescriptPath = join(directory, 'integerFormRules.ts')
    const source = JSON.parse(readFileSync(fixture, 'utf8'))
    source.supplemental['plurals-type-cardinal'].zu['pluralRule-count-one'] =
      'i < 2 @integer 0, 1'
    writeFileSync(sourcePath, JSON.stringify(source))
    writeFileSync(phpPath, 'existing PHP')
    writeFileSync(typescriptPath, 'existing TypeScript')

    expect(() =>
      writeIntegerForms({ sourcePath, phpPath, typescriptPath }),
    ).toThrow('Unsupported CLDR condition for zu/one: i < 2')
    expect(readFileSync(phpPath, 'utf8')).toBe('existing PHP')
    expect(readFileSync(typescriptPath, 'utf8')).toBe('existing TypeScript')
  } finally {
    rmSync(directory, { recursive: true, force: true })
  }
})
