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
  clearDirectory,
  readStands,
  standEntries,
  unbuiltPages,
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
