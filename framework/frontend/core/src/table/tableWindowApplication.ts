import { type TableViewportDescriptor } from '../connection/HilosConnection.js'

/** Table key of the Service keys window on the Integrations page. */
export const INTEGRATIONS_SERVICE_KEYS_TABLE = 'hilosIntegrationsServiceKeys'

/** Apply one Service keys result before publishing its ready revision. */
export const applyTableWindow = Symbol('applyTableWindow')

/** Check a retained snapshot against live or opening viewport controls. */
export const matchesRetainedWindow = Symbol('matchesRetainedWindow')

/** Request the current controls using known opening metadata after a refusal. */
export const correctTableWindow = Symbol('correctTableWindow')

/** Whether a complete window is being applied to the Service keys controller. */
export const applyingTableWindow = Symbol('applyingTableWindow')

export interface TableWindowApplication {
  readonly isCurrent: () => boolean
  /** Draw an older projection, learn controls for a refusal, or ask for matching rows. */
  readonly mode?: 'display' | 'controls' | 'correct'
  readonly frozenSince?: number
}

/** Detach the JSON-shaped controls from the objects the sender can still edit. */
export function snapshotWindowDescriptor(
  descriptor: TableViewportDescriptor,
): TableViewportDescriptor {
  return JSON.parse(JSON.stringify(descriptor)) as TableViewportDescriptor
}

/** Compare the viewport the server reads, without its presentation declarations. */
export function sameWindowDescriptor(
  left: TableViewportDescriptor | null,
  right: TableViewportDescriptor | null,
): boolean {
  if (left === null || right === null) return left === right

  return (
    left.limit === right.limit &&
    left.pageIndex === right.pageIndex &&
    left.anchorDirection === right.anchorDirection &&
    sameJsonValue(left.anchor, right.anchor) &&
    sameJsonValue(left.sort ?? [], right.sort ?? []) &&
    sameJsonValue(left.filter, right.filter)
  )
}

/** Compare filter values and row projections without depending on object key order. */
export function sameJsonValue(left: unknown, right: unknown): boolean {
  if (left === right) return true
  if (
    left === null ||
    right === null ||
    typeof left !== 'object' ||
    typeof right !== 'object'
  ) {
    return false
  }
  if (Array.isArray(left) || Array.isArray(right)) {
    return (
      Array.isArray(left) &&
      Array.isArray(right) &&
      left.length === right.length &&
      left.every((value, index) => sameJsonValue(value, right[index]))
    )
  }
  const leftPrototype: unknown = Object.getPrototypeOf(left)
  const rightPrototype: unknown = Object.getPrototypeOf(right)
  if (
    (leftPrototype !== Object.prototype && leftPrototype !== null) ||
    (rightPrototype !== Object.prototype && rightPrototype !== null)
  ) {
    return false
  }
  const leftMap = left as Record<string, unknown>
  const rightMap = right as Record<string, unknown>
  const keys = Object.keys(leftMap).filter((key) => leftMap[key] !== undefined)
  const rightKeys = Object.keys(rightMap).filter(
    (key) => rightMap[key] !== undefined,
  )
  return (
    keys.length === rightKeys.length &&
    keys.every(
      (key) =>
        Object.hasOwn(rightMap, key) &&
        sameJsonValue(leftMap[key], rightMap[key]),
    )
  )
}
