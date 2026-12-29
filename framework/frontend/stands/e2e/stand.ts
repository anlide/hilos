import { relative, sep } from 'node:path'
import { fileURLToPath } from 'node:url'

import { readBuiltStands } from '../../scripts/componentStands.mjs'

const pages = readBuiltStands(
  fileURLToPath(new URL('../dist/', import.meta.url)),
)
const testDir = fileURLToPath(new URL('./tests/', import.meta.url))

// SCAFFOLD: the first migrated specs will resolve their own stand paths.
export function standPath(specUrl: string): string {
  const spec = relative(testDir, fileURLToPath(specUrl))
  const [sdk, component, name, ...rest] = spec.split(sep)
  if (!name?.endsWith('.spec.ts') || rest.length > 0) {
    throw new Error(
      `Expected a stand spec at tests/<sdk>/<component>/*.spec.ts: ${spec}`,
    )
  }
  const page = pages.find(
    (page) => page.sdk === sdk && page.component === component,
  )
  if (!page) {
    throw new Error(`No built stand page for ${sdk}/${component}`)
  }
  return page.path
}
