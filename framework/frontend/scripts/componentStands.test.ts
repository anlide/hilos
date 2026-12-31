// The rules of the component stands command against a real tmp dir: which folders
// are pages, what refuses a build before it starts, and what a finished build
// leaves behind.
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  readdirSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, beforeEach, expect, it } from 'vitest'

import {
  catalogHtml,
  clearDirectory,
  readBuiltStands,
  readStands,
  standEntries,
  unbuiltPages,
  writeCatalog,
  writePageList,
} from './componentStands.mjs'

let dir: string

beforeEach(() => {
  dir = mkdtempSync(join(tmpdir(), 'hilos-component-stands-'))
  for (const sdk of ['vue', 'react', 'angular']) mkdirSync(join(dir, sdk))
  registerAngular([])
})

afterEach(() => {
  rmSync(dir, { recursive: true, force: true })
})

/** Write `path` inside the tmp dir, creating its parents. */
function write(path: string, content = ''): void {
  const full = join(dir, path)
  mkdirSync(join(full, '..'), { recursive: true })
  writeFileSync(full, content)
}

/** The Angular workspace file with one build configuration per component. */
function registerAngular(components: string[]): void {
  const configurations = Object.fromEntries(
    components.map((component) => [component, {}]),
  )
  write(
    'angular/angular.json',
    JSON.stringify({
      projects: {
        'component-stands': { architect: { build: { configurations } } },
      },
    }),
  )
}

it('lists the pages by view layer and then by name, past the service folders', () => {
  write('angular/modal/index.html')
  registerAngular(['modal'])
  write('react/popup/index.html')
  write('vue/popup/index.html')
  write('vue/modal/index.html')
  write('vue/vite.config.ts')
  write('vue/node_modules/some-package/index.html')
  write('vue/dist/index.html')
  write('vue/.vite/index.html')

  expect(readStands(dir)).toEqual({
    pages: [
      { sdk: 'vue', component: 'modal', path: '/vue/modal/' },
      { sdk: 'vue', component: 'popup', path: '/vue/popup/' },
      { sdk: 'react', component: 'popup', path: '/react/popup/' },
      { sdk: 'angular', component: 'modal', path: '/angular/modal/' },
    ],
    refusals: [],
  })
})

it('refuses a folder without an index.html instead of losing it', () => {
  write('vue/modal/index.html')
  write('vue/popup/main.ts')

  expect(readStands(dir).refusals).toEqual([
    expect.stringContaining('vue/popup'),
  ])
})

it('refuses an Angular page angular.json does not know', () => {
  write('angular/modal/index.html')
  write('angular/popup/index.html')
  registerAngular(['modal'])

  expect(readStands(dir).refusals).toEqual([
    expect.stringContaining('angular/popup'),
  ])
})

it('refuses an angular.json entry whose folder is gone', () => {
  write('angular/modal/index.html')
  registerAngular(['modal', 'popup'])

  expect(readStands(dir).refusals).toEqual([
    expect.stringContaining('angular/popup'),
  ])
})

it('refuses a tree with no page in any view layer', () => {
  expect(readStands(dir)).toEqual({
    pages: [],
    refusals: [expect.stringContaining('no stand pages')],
  })
})

it('hands Vite one entry per page of its own view layer', () => {
  write('vue/modal/index.html')
  write('vue/popup/index.html')
  write('react/table/index.html')

  expect(standEntries(join(dir, 'vue'))).toEqual({
    modal: join(dir, 'vue/modal/index.html'),
    popup: join(dir, 'vue/popup/index.html'),
  })
})

it('empties the output directory without replacing it', () => {
  write('dist/vue/modal/index.html')
  write('dist/pages.json')
  const { ino } = statSync(join(dir, 'dist'))

  clearDirectory(join(dir, 'dist'))

  expect(readdirSync(join(dir, 'dist'))).toEqual([])
  expect(statSync(join(dir, 'dist')).ino).toBe(ino)
})

it('creates the output directory of a first build', () => {
  clearDirectory(join(dir, 'dist'))

  expect(existsSync(join(dir, 'dist'))).toBe(true)
})

it('names the pages a build left without an index.html', () => {
  const modal = { sdk: 'vue', component: 'modal', path: '/vue/modal/' }
  const popup = { sdk: 'vue', component: 'popup', path: '/vue/popup/' }
  write('dist/vue/modal/index.html')
  write('dist/vue/popup/main.js')

  expect(unbuiltPages(join(dir, 'dist'), [modal, popup])).toEqual([popup])
})

it('links every built page from the catalog once, and no other pair', () => {
  const html = catalogHtml([
    { sdk: 'vue', component: 'popup', path: '/vue/popup/' },
    { sdk: 'react', component: 'popup', path: '/react/popup/' },
    { sdk: 'angular', component: 'modal', path: '/angular/modal/' },
  ])

  const links = [...html.matchAll(/<a\b[^>]*\bhref="([^"]*)"/g)]
  expect(links.map(([, href]) => href)).toEqual([
    '/angular/modal/',
    '/vue/popup/',
    '/react/popup/',
  ])
})

it('puts the catalog at the root and its stylesheet where the page links it', () => {
  const distDir = join(dir, 'dist')
  mkdirSync(distDir)
  write('bootstrap.css', '/* bootstrap */')
  const html = catalogHtml([
    { sdk: 'vue', component: 'modal', path: '/vue/modal/' },
  ])

  writeCatalog(distDir, html, join(dir, 'bootstrap.css'))

  expect(readFileSync(join(distDir, 'index.html'), 'utf8')).toBe(html)
  const [, stylesheet] = html.match(/<link rel="stylesheet" href="([^"]*)"/)!
  expect(readFileSync(join(distDir, stylesheet), 'utf8')).toBe(
    '/* bootstrap */',
  )
})

it('writes the page list as pages.json', () => {
  mkdirSync(join(dir, 'dist'))

  writePageList(join(dir, 'dist'), [
    { sdk: 'vue', component: 'modal', path: '/vue/modal/' },
  ])

  expect(
    JSON.parse(readFileSync(join(dir, 'dist/pages.json'), 'utf8')),
  ).toEqual({
    pages: [{ sdk: 'vue', component: 'modal', path: '/vue/modal/' }],
  })
})

it('reads the listed builds in order, even when two SDKs have the same component', () => {
  const distDir = join(dir, 'dist')
  const pages = [
    { sdk: 'react', component: 'modal', path: '/react/modal/' },
    { sdk: 'vue', component: 'modal', path: '/vue/modal/' },
  ]
  write('dist/vue/modal/index.html')
  write('dist/react/modal/index.html')
  write('dist/angular/popup/index.html')
  writePageList(distDir, pages)

  expect(readBuiltStands(distDir)).toEqual(pages)
})

it('refuses a missing page list even when the page files exist', () => {
  write('vue/modal/index.html')
  write('dist/vue/modal/index.html')

  expect(() => readBuiltStands(join(dir, 'dist'))).toThrow(
    /Cannot read built stand list .*pages\.json: ENOENT/,
  )
})

it('names the page list when its JSON is malformed', () => {
  write('dist/pages.json', '{')

  expect(() => readBuiltStands(join(dir, 'dist'))).toThrow(
    /Cannot read built stand list .*pages\.json: .*JSON/,
  )
})

it('refuses an empty list or a page with an invalid SDK or component', () => {
  const distDir = join(dir, 'dist')
  for (const list of [null, {}, { pages: {} }, { pages: [] }]) {
    write('dist/pages.json', JSON.stringify(list))
    expect(() => readBuiltStands(distDir)).toThrow(
      /pages\.json: expected a nonempty pages array/,
    )
  }
  for (const page of [
    null,
    { sdk: 'svelte', component: 'modal', path: '/svelte/modal/' },
  ]) {
    write('dist/pages.json', JSON.stringify({ pages: [page] }))
    expect(() => readBuiltStands(distDir)).toThrow(
      /pages\.json: page 1 has an unknown SDK/,
    )
  }
  for (const component of [undefined, 1, '', ' ', '.', 'modal/compact']) {
    write(
      'dist/pages.json',
      JSON.stringify({
        pages: [{ sdk: 'vue', component, path: `/vue/${component}/` }],
      }),
    )
    expect(() => readBuiltStands(distDir)).toThrow(
      /pages\.json: page 1 has an invalid component name/,
    )
  }
})

it('refuses duplicate pages and paths that disagree with the SDK or component', () => {
  const distDir = join(dir, 'dist')
  const modal = { sdk: 'vue', component: 'modal', path: '/vue/modal/' }
  write('dist/vue/modal/index.html')
  writePageList(distDir, [modal, modal])

  expect(() => readBuiltStands(distDir)).toThrow(
    'pages.json: duplicate page /vue/modal/',
  )

  for (const path of ['/react/modal/', '/vue/popup/', '/vue/modal']) {
    writePageList(distDir, [{ ...modal, path }])
    expect(() => readBuiltStands(distDir)).toThrow(
      'pages.json: expected page path /vue/modal/',
    )
  }
})

it('names all missing built index.html files in page list order', () => {
  const distDir = join(dir, 'dist')
  write('dist/vue/modal/index.html')
  writePageList(distDir, [
    { sdk: 'vue', component: 'modal', path: '/vue/modal/' },
    { sdk: 'react', component: 'modal', path: '/react/modal/' },
    { sdk: 'angular', component: 'popup', path: '/angular/popup/' },
  ])

  expect(() => readBuiltStands(distDir)).toThrow(
    new Error(
      `${join(distDir, 'pages.json')}: missing built files /react/modal/index.html, /angular/popup/index.html`,
    ),
  )
})

it('refuses an index.html directory as a missing built file', () => {
  const distDir = join(dir, 'dist')
  mkdirSync(join(distDir, 'vue/modal/index.html'), { recursive: true })
  writePageList(distDir, [
    { sdk: 'vue', component: 'modal', path: '/vue/modal/' },
  ])

  expect(() => readBuiltStands(distDir)).toThrow(
    new Error(
      `${join(distDir, 'pages.json')}: missing built files /vue/modal/index.html`,
    ),
  )
})
