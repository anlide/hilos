// React mounting and lifecycle for the shared LanguageMenu scenarios.
import { HilosLanguageMenu, HilosLayout } from '@hilos/react/base'
import { act, cleanup, render } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'

import { registerLanguageMenuCases } from '../../test-support/languageMenuCases.js'
import {
  withLanguageMenuState,
  type WithLanguageMenu,
} from '../../test-support/languageMenuFixtures.js'

const withLanguageMenu: WithLanguageMenu = async (input, steps) => {
  await withLanguageMenuState(input, async (server) => {
    const host = document.body.appendChild(document.createElement('div'))
    let mounted: { unmount(): void } | undefined
    let destroyed = false
    const unmount = async (): Promise<void> => {
      if (destroyed) return
      destroyed = true
      try {
        mounted?.unmount()
      } finally {
        // Also owns roots registered by a render that failed before returning.
        cleanup()
        host.remove()
      }
    }
    try {
      // The shell mounts the language icon. Header cases use that shell; the
      // rest draw the menu on its own.
      mounted = render(
        input.shell ? (
          <HilosLayout
            connection={server.connection}
            nav={<a href="/home">Home</a>}
          >
            <p data-id="page-body">Page</p>
          </HilosLayout>
        ) : (
          <HilosLanguageMenu />
        ),
        { container: host },
      )
      await steps({
        root: host,
        server,
        async update(change) {
          act(change)
        },
        async keyboardFlush() {
          await act(async () => {
            vi.advanceTimersToNextFrame()
          })
        },
        async settle() {
          await act(async () => {
            await vi.advanceTimersByTimeAsync(0)
          })
        },
        async advance(milliseconds) {
          await act(async () => {
            await vi.advanceTimersByTimeAsync(milliseconds)
          })
        },
        unmount,
      })
    } finally {
      await unmount()
    }
  })
}

registerLanguageMenuCases('React', { describe, it, expect }, withLanguageMenu)
