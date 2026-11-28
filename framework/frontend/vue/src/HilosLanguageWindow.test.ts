// Vue mounting and lifecycle for the shared LanguageWindow scenarios. The window is
// the shell's own and is not exported, so it is mounted from its file.
import { describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'

import { registerLanguageWindowCases } from '../../test-support/languageWindowCases.js'
import {
  withLanguageWindowState,
  type WithLanguageWindow,
} from '../../test-support/languageWindowFixtures.js'
import HilosLanguageWindow from './HilosLanguageWindow.vue'

const withLanguageWindow: WithLanguageWindow = async (input, steps) => {
  await withLanguageWindowState(input, async (server) => {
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
      app = createApp({ render: () => h(HilosLanguageWindow) })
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

registerLanguageWindowCases('Vue', { describe, it, expect }, withLanguageWindow)
