// Angular mounting and lifecycle for the shared LanguageWindow scenarios.
import { ApplicationRef } from '@angular/core'
import { TestBed } from '@angular/core/testing'
import {
  hilosLanguageWindowView,
  hilosToasts,
  openLanguageWindow,
  showLanguageWindowView,
} from '@hilos/core/base'
import { describe, expect, it, vi } from 'vitest'

import {
  byId,
  DEFAULT_TAB_LANGUAGE,
  LANGUAGE_CHOICE_REFUSAL,
} from '../../test-support/languageMenuFixtures.js'
import { registerLanguageWindowCases } from '../../test-support/languageWindowCases.js'
import {
  withLanguageWindowState,
  type WithLanguageWindow,
} from '../../test-support/languageWindowFixtures.js'
import { HilosLanguageWindow } from '../src/HilosLanguageWindow.js'

const withLanguageWindow: WithLanguageWindow = async (input, steps) => {
  await withLanguageWindowState(input, async (server) => {
    const fixture = TestBed.createComponent(HilosLanguageWindow)
    const root = fixture.nativeElement as HTMLElement
    let destroyed = false
    const update = (): void => {
      if (!destroyed) fixture.detectChanges()
    }
    const unmount = async (): Promise<void> => {
      if (destroyed) return
      destroyed = true
      try {
        fixture.destroy()
      } finally {
        root.remove()
      }
    }

    try {
      update()
      await steps({
        root,
        server,
        async update(change) {
          change()
          update()
        },
        async settle() {
          await vi.advanceTimersByTimeAsync(0)
          update()
          if (destroyed) TestBed.inject(ApplicationRef).tick()
        },
        async advance(milliseconds) {
          await vi.advanceTimersByTimeAsync(milliseconds)
          update()
        },
        unmount,
      })
    } finally {
      try {
        await unmount()
      } finally {
        TestBed.resetTestingModule()
      }
    }
  })
}

registerLanguageWindowCases(
  'Angular',
  { describe, it, expect },
  withLanguageWindow,
)

describe('LanguageWindow Angular refusal', () => {
  it('shows a refusal only in the opening that sent the choice', async () => {
    await withLanguageWindow({}, async (view) => {
      const { server } = view
      const body = () => document.querySelector('[data-id="language-window"]')
      const error = () =>
        body()?.querySelector('[data-id="hilos-action-error"]')
      const chooseRussian = () =>
        byId(document.body, 'language-window-language-ru').click()

      await view.update(() => openLanguageWindow())
      await view.update(chooseRussian)
      expect(server.sendAction).toHaveBeenCalledOnce()
      await view.update(() => server.handshake(DEFAULT_TAB_LANGUAGE, 2))
      expect(body()).toBeNull()
      await view.update(() => openLanguageWindow())
      expect(body()?.querySelector('fieldset')?.disabled).toBe(true)

      await view.update(() => server.reply('fail', '1'))
      await view.settle()
      expect(hilosLanguageWindowView.get()).toBe('simple')
      expect(body()?.querySelector('fieldset')?.disabled).toBe(false)
      expect(error()).toBeNull()
      expect(hilosToasts.toasts.get()).toMatchObject([
        { message: LANGUAGE_CHOICE_REFUSAL, severity: 'error' },
      ])

      await view.update(chooseRussian)
      expect(server.sendAction).toHaveBeenCalledTimes(2)
      await view.update(() => showLanguageWindowView('full'))
      await view.update(() => server.reply('fail'))
      await view.settle()
      expect(hilosLanguageWindowView.get()).toBe('full')
      expect(error()?.textContent).toContain(LANGUAGE_CHOICE_REFUSAL)
    })
  })
})
