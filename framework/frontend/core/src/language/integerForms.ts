import {
  integerFormCategoriesForGroup,
  integerFormGroupForTag,
  selectIntegerFormForGroup,
  type IntegerFormCategory,
} from './integerFormRules.js'

/** Cardinal categories for integer counts. */
export type IntegerForm = IntegerFormCategory

function resolveGroup(tag: string): number {
  const match =
    typeof tag === 'string' ? /^([a-z]{2,3})(?:-[A-Z]{2})?$/.exec(tag) : null
  if (match === null) {
    throw new TypeError('Expected a canonical language tag for integer forms.')
  }

  // The generated rules always contain the CLDR fallback tag.
  return (
    integerFormGroupForTag(tag) ??
    integerFormGroupForTag(match[1]) ??
    integerFormGroupForTag('und')!
  )
}

/** List the reachable integer forms in CLDR order for a complete translation's tag. */
export function integerFormsFor(tag: string): readonly IntegerForm[] {
  return Object.freeze([...integerFormCategoriesForGroup(resolveGroup(tag))])
}

/** Select the form for the magnitude of a safe integer and a complete translation's tag. */
export function selectIntegerForm(tag: string, count: number): IntegerForm {
  if (typeof count !== 'number') {
    throw new TypeError('Expected a number for integer forms.')
  }
  if (!Number.isSafeInteger(count)) {
    throw new RangeError('Count is outside the supported integer form range.')
  }

  return selectIntegerFormForGroup(resolveGroup(tag), count)
}
