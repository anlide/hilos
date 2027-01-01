import { registerModalGeometryScenarios } from '../../../../../e2e/modalGeometryScenarios.js'
import { standPath } from '../../../stand.js'
import { expect, test } from '../../../test.js'

// spec-owner: stand — the modal geometry fixture, no product involved

const SCREENS = [
  { width: 1440, height: 900 },
  { width: 768, height: 1024 },
  { width: 375, height: 667 },
] as const

for (const screen of SCREENS) {
  test.describe(`modal geometry at ${screen.width}`, () => {
    test.use({ viewport: screen, colorScheme: 'light' })
    registerModalGeometryScenarios(test, expect, standPath(import.meta.url))
  })
}
