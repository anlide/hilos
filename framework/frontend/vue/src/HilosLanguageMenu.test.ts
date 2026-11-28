// Vue mounting and lifecycle for the shared LanguageMenu scenarios.
import { HilosLanguageMenu, HilosLayout } from '@hilos/vue/base'
import { describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'

import { registerLanguageMenuCases } from '../../test-support/languageMenuCases.js'
import {
  withLanguageMenuState,
  type WithLanguageMenu,
} from '../../test-support/languageMenuFixtures.js'

const withLanguageMenu: WithLanguageMenu = async (input, steps) => {
  await withLanguageMenuState(input, async (server) => {
    const host = document.body.appendChild(document.createElement('div'))
    let app: App | undefined
    let destroyed = false
    const unmount = async (): Promise<void> => {
      if (destroyed) {
        return
      }
      destroyed = true
      try {
        app?.unmount()
        await nextTick()
      } finally {
        host.remove()
      }
    }
    try {
      app = createApp({
        render: () =>
          input.shell
            ? h(
                HilosLayout,
                {
                  connection: server.connection,
                },
                {
                  default: () => h('p', { 'data-id': 'page-body' }, 'Page'),
                  nav: () => h('a', { href: '/home' }, 'Home'),
                  user: () => h('span', { 'data-id': 'user-slot' }, 'Ada'),
                },
              )
            : h(HilosLanguageMenu),
      })
      const mountErrors: unknown[] = []
      app.config.errorHandler = (failure) => mountErrors.push(failure)
      app.mount(host)
      app.config.errorHandler = undefined
      if (mountErrors.length > 0) {
        throw mountErrors[0]
      }
      await nextTick()
      await steps({
        root: host,
        server,
        async update(change) {
          change()
          await nextTick()
          await nextTick()
        },
        async keyboardFlush() {
          await nextTick()
          await nextTick()
        },
        async settle() {
          await vi.advanceTimersByTimeAsync(0)
          await nextTick()
        },
        async advance(milliseconds) {
          await vi.advanceTimersByTimeAsync(milliseconds)
          await nextTick()
        },
        unmount,
      })
    } finally {
      await unmount()
    }
  })
}

registerLanguageMenuCases('Vue', { describe, it, expect }, withLanguageMenu)
