import { test as base } from '@playwright/test'

import { withAdaptiveTimeouts } from '../../e2e/adaptiveTimeouts.js'

// SCAFFOLD: the first migrated specs will import this local entry.
export const test = withAdaptiveTimeouts(base)
export { expect } from '@playwright/test'
