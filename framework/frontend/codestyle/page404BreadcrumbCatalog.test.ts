import {
  cpSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterEach, beforeEach, expect, it } from 'vitest'

import { LAYERS, type Layer } from './adminPages.js'
import {
  checkRepository,
  PAGE_404_BREADCRUMB_CATALOG_RULE_ID as RULE,
} from './page404BreadcrumbCatalog.js'

const FIXTURES = join(
  dirname(fileURLToPath(import.meta.url)),
  'fixtures/page404BreadcrumbCatalog',
)
const PROVIDER = 'backend/Catalog/Storefront.php'
let root: string

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'hilos-breadcrumb-catalog-'))
  cpSync(join(FIXTURES, 'framework'), join(root, 'framework'), {
    recursive: true,
  })
})
afterEach(() => rmSync(root, { recursive: true, force: true }))

function project(layer: Layer, name: string = layer): string {
  const path = join(root, 'demo', name)
  const src = join(path, 'frontend/src')
  mkdirSync(src, { recursive: true })
  cpSync(join(FIXTURES, layer), src, { recursive: true })
  cpSync(join(FIXTURES, 'keys.ts'), join(src, 'keys.ts'))
  cpSync(join(FIXTURES, 'backend'), join(path, 'backend'), { recursive: true })
  return path
}

function replace(path: string, before: string, after: string): void {
  const original = readFileSync(path, 'utf8')
  expect(original).toContain(before)
  writeFileSync(path, original.replace(before, after))
}

it('accepts project and base catalog entries and pages rendered by a catalog head', () => {
  for (const layer of LAYERS) project(layer)
  expect(checkRepository(root)).toEqual([])
})

const trailSites = {
  vue: 'ProductTrail.vue:6',
  react: 'Goods.tsx:6',
  angular: 'app/trail.html:2',
}

it.each(LAYERS)(
  'reports the registered %s page even when all of its crumb links are cataloged',
  (layer) => {
    const path = project(layer)
    replace(join(path, PROVIDER), 'Keys::DETAILS =>', "'other' =>")
    expect(checkRepository(root)).toEqual([
      `${RULE} demo/${layer}/frontend/src/${trailSites[layer]} — ${layer} page 'shop_item' supplies crumbs; declare 'shop_item' in PageCatalog`,
    ])
  },
)

it('keeps the same page key independent in projects inheriting different providers', () => {
  project('vue')
  const shop = project('react')
  replace(
    join(shop, 'backend/Hilos.php'),
    'extends CatalogFacade',
    'extends \\Hilos\\Hilos',
  )
  expect(checkRepository(root)).toEqual([
    `${RULE} demo/react/frontend/src/${trailSites.react} — react page 'shop_item' supplies crumbs; declare 'shop_item' in PageCatalog`,
  ])
})

it('reports an unreadable provider where the project selected it', () => {
  const path = project('vue')
  rmSync(join(path, PROVIDER))
  expect(checkRepository(root)).toEqual([
    `${RULE} demo/vue/backend/CatalogFacade.php:9 — cannot find Shop\\Catalog\\Storefront at demo/vue/${PROVIDER}`,
  ])
})

it('reports an unresolved catalog key at the array entry', () => {
  const path = project('angular')
  replace(join(path, PROVIDER), 'Keys::DETAILS =>', 'Keys::REMOVED =>')
  expect(checkRepository(root)).toEqual([
    `${RULE} demo/angular/${PROVIDER}:12 — cannot resolve PageCatalog key Keys::REMOVED`,
  ])
})

it('reports the binding when a lazy loader selects a missing export', () => {
  const path = project('react')
  replace(
    join(path, 'frontend/src/App.tsx'),
    'views.Details',
    'views.Unavailable',
  )
  expect(checkRepository(root)).toEqual([
    expect.stringContaining(
      'demo/react/frontend/src/App.tsx:7 — react: cannot resolve the page view',
    ),
  ])
})

it('points to an inline Angular breadcrumb bound to a page through a child selector', () => {
  const path = project('angular')
  replace(join(path, PROVIDER), 'Keys::DETAILS =>', "'other' =>")
  const component = join(path, 'frontend/src/app/goods.ts')
  replace(component, 'imports: TRAIL_IMPORTS', 'imports: [...TRAIL_IMPORTS]')
  replace(
    component,
    "templateUrl: './trail.html'",
    'template: `\n    <hilos-breadcrumb [crumbs]="[]" />\n  `',
  )
  expect(checkRepository(root)).toEqual([
    `${RULE} demo/angular/frontend/src/app/goods.ts:8 — angular page 'shop_item' supplies crumbs; declare 'shop_item' in PageCatalog`,
  ])
})

it('checks only the effective binding after a project overrides a view', () => {
  const path = project('vue')
  replace(join(path, PROVIDER), 'Keys::DETAILS =>', "'other' =>")
  replace(
    join(path, 'frontend/src/App.vue'),
    '[PAGE_PRODUCT]: Goods,',
    '...{ [PAGE_PRODUCT]: Goods },\n  [PAGE_PRODUCT]: Section,',
  )
  expect(checkRepository(root)).toEqual([])
})

it('points to a missing external template even for a cataloged Angular page', () => {
  const path = project('angular')
  rmSync(join(path, 'frontend/src/app/trail.html'))
  expect(checkRepository(root)).toEqual([
    `${RULE} demo/angular/frontend/src/app/trail.html:1 — cannot find the declared source file`,
  ])
})

it('requires a separate identity for an admin registration of the same view', () => {
  const path = project('react')
  const app = join(path, 'frontend/src/App.tsx')
  replace(app, 'import { Summary }', 'import { Details, Summary }')
  replace(app, 'section: Summary,', 'section: Summary, admin_goods: Details,')
  expect(checkRepository(root)).toEqual([
    `${RULE} demo/react/frontend/src/${trailSites.react} — react page 'admin_goods' supplies crumbs; declare 'admin_goods' in PageCatalog`,
  ])
})
