import { createSignal, type AuthGate } from '@hilos/core/base'
import { hilosRouterKey } from '@hilos/vue/base'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'

import App from './App.vue'

enableAutoUnmount(afterEach)

const authGate: AuthGate = {
  modalOpen: createSignal(false),
  requireAuth() {},
  dismiss() {},
}

function mountMenu(path: string) {
  const currentPath = createSignal(path)
  const wrapper = mount(App, {
    props: { authGate },
    global: {
      provide: { [hilosRouterKey]: { currentPath, navigate() {} } },
      stubs: {
        HilosLayout: { template: '<nav><slot name="nav" /></nav>' },
      },
    },
  })
  const menu = wrapper.get('nav')
  const links = () => menu.findAll('a')
  const currentLinks = () =>
    menu
      .findAll('a[aria-current]')
      .map((link) => [link.text(), link.attributes('aria-current')])

  return { currentPath, links, currentLinks }
}

const menuLinks = [
  ['Factory', '/factory'],
  ['Demos', '/demos'],
  ['Video', '/video'],
  ['History', '/history'],
  ['Contacts', '/contacts'],
] as const

describe('App header menu', () => {
  it('links to the five site pages in order', () => {
    const { links } = mountMenu('/')

    expect(
      links().map((link) => [link.text(), link.attributes('href')]),
    ).toEqual(menuLinks)
  })

  it.each(menuLinks)('marks %s as the current page on %s', (label, path) => {
    expect(mountMenu(path).currentLinks()).toEqual([[label, 'page']])
  })

  it.each(['/factory/pipeline', '/factory/checks', '/factory/dark'])(
    'marks Factory as the current section on %s',
    (path) => {
      expect(mountMenu(path).currentLinks()).toEqual([['Factory', 'location']])
    },
  )

  it.each(['/', '/about'])('has no current menu link on %s', (path) => {
    expect(mountMenu(path).currentLinks()).toEqual([])
  })

  it('updates the current mark as the mounted menu follows the route', async () => {
    const { currentPath, currentLinks } = mountMenu('/factory/pipeline')
    expect(currentLinks()).toEqual([['Factory', 'location']])

    currentPath.set('/factory')
    await nextTick()
    expect(currentLinks()).toEqual([['Factory', 'page']])

    currentPath.set('/demos')
    await nextTick()
    expect(currentLinks()).toEqual([['Demos', 'page']])

    currentPath.set('/')
    await nextTick()
    expect(currentLinks()).toEqual([])
  })
})
