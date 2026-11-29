// React mounting and lifecycle for the shared LanguageWindow scenarios. The
// window is the shell's own and is not exported, so the test imports it from
// its file.
import { act, cleanup, render } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'

import { registerLanguageWindowCases } from '../../test-support/languageWindowCases.js'
import {
  withLanguageWindowState,
  type WithLanguageWindow,
} from '../../test-support/languageWindowFixtures.js'
import { HilosLanguageWindow } from '../src/HilosLanguageWindow.js'

const withLanguageWindow: WithLanguageWindow = async (input, steps) => {
  await withLanguageWindowState(input, async (server) => {
    const host = document.body.appendChild(document.createElement('div'))
    let mounted: { unmount(): void } | undefined
    let destroyed = false
    const unmount = async (): Promise<void> => {
      if (destroyed) {
        return
      }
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
      mounted = render(<HilosLanguageWindow />, { container: host })
      await steps({
        root: host,
        server,
        async update(change) {
          act(change)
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

registerLanguageWindowCases(
  'React',
  { describe, it, expect },
  withLanguageWindow,
)
