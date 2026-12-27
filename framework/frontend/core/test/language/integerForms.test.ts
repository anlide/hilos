import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import {
  integerFormsFor,
  selectIntegerForm,
  type IntegerForm,
} from '../../src/language/integerForms.js'

interface IntegerFormExamples {
  tags: string[]
  categories: IntegerForm[]
  samples: [count: number, expected: IntegerForm][]
}

const examples = JSON.parse(
  readFileSync(
    new URL(
      '../../../../tests/Fixtures/I18n/integer-forms.json',
      import.meta.url,
    ),
    'utf8',
  ),
) as IntegerFormExamples[]

describe('integer forms', () => {
  it('lists the forms in CLDR order and protects the returned arrays', () => {
    for (const { tags, categories } of examples) {
      for (const tag of tags) {
        const forms = integerFormsFor(tag)
        expect(forms, tag).toEqual(categories)
        expect(Object.isFrozen(forms), tag).toBe(true)
      }
    }

    expect(Reflect.set(integerFormsFor('en'), 0, 'other')).toBe(false)
    expect(integerFormsFor('en')).toEqual(['one', 'other'])
  })

  it('selects a listed form for each count in the shared examples', () => {
    for (const { tags, samples } of examples) {
      for (const tag of tags) {
        const forms = integerFormsFor(tag)
        for (const [count, expected] of samples) {
          const form = selectIntegerForm(tag, count)
          const input = `${tag}, ${count}`
          expect(form, input).toBe(expected)
          expect(forms, input).toContain(form)
        }
      }
    }
  })

  it('rejects invalid tags, non-number counts and counts outside the safe integers', () => {
    const invalidTags: unknown[] = [
      '',
      'e',
      'engl',
      'EN',
      'en-us',
      'en_US',
      'en-US-CA',
      ' en',
      'en\n',
      42,
      null,
      ['en'],
    ]
    for (const tag of invalidTags) {
      expect(() => integerFormsFor(tag as string)).toThrow(TypeError)
      expect(() => selectIntegerForm(tag as string, 1)).toThrow(TypeError)
    }

    const nonNumberCounts: unknown[] = ['1', null, true, [1]]
    for (const count of nonNumberCounts) {
      expect(() => selectIntegerForm('en', count as number)).toThrow(TypeError)
    }

    const invalidCounts = [
      1.5,
      Number.NaN,
      Number.POSITIVE_INFINITY,
      Number.NEGATIVE_INFINITY,
      Number.MAX_SAFE_INTEGER + 1,
      Number.MIN_SAFE_INTEGER - 1,
    ]
    for (const count of invalidCounts) {
      expect(() => selectIntegerForm('en', count)).toThrow(RangeError)
    }
  })
})
