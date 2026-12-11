/** Covered by the demo's own sample and tests. */
export const GARDEN_WATERED_SIGNAL = 'garden_watered'

/** Named only by the framework's sample and tests, which cover no demo. */
export const GARDEN_WEEDED_SIGNAL = 'garden_weeded'

export const GARDEN_SIGNAL_SCHEMAS: Record<string, string> = {
  [GARDEN_WATERED_SIGNAL]: 'watered',
  [GARDEN_WEEDED_SIGNAL]: 'weeded',
}
