// The shell's side of the language window: it mounts the window over any page,
// takes it away under maintenance, and opens it from the header menu.
import { hilosLanguageWindowView, openLanguageWindow } from '@hilos/core/base'
import type * as Vitest from 'vitest'

import type {
  LayoutChromeView,
  MountLayoutChrome,
} from './layoutChromeFixtures.js'
import { byId, shown } from './languageMenuFixtures.js'
import {
  withLanguageWindowState,
  type LanguageWindowServer,
} from './languageWindowFixtures.js'

type LayoutLanguageWindowRunner = Pick<
  typeof Vitest,
  'describe' | 'it' | 'expect'
>

function windowBody(): HTMLElement | null {
  return document.querySelector('[data-id="language-window"]')
}

function windowDialog(): HTMLElement | null {
  return windowBody()?.closest<HTMLElement>('[role="dialog"]') ?? null
}

/** The shell's language icon, opened menu and the language window, in one Layout. */
export function registerLayoutLanguageWindowCases(
  sdk: string,
  runner: LayoutLanguageWindowRunner,
  mount: MountLayoutChrome,
): void {
  const { describe, it, expect } = runner

  async function withShell(
    steps: (
      view: LayoutChromeView,
      server: LanguageWindowServer,
    ) => Promise<void>,
  ): Promise<void> {
    await withLanguageWindowState({}, async (server) => {
      let view: LayoutChromeView | undefined
      try {
        view = await mount({
          connection: server.connection,
          user: { dataId: 'user-slot', text: 'Ada' },
        })
        await steps(view, server)
      } finally {
        await view?.unmount()
      }
    })
  }

  describe(`HilosLayout language window on ${sdk}`, () => {
    it('LW01 draws the window over the page when it is opened', async () => {
      await withShell(async (view) => {
        expect(windowBody()).toBeNull()

        await view.flush(() => openLanguageWindow())
        expect(windowDialog()?.getAttribute('aria-label')).toBe('Language')
        expect(byId(view.root, 'page-body').textContent).toBe('Page')
      })
    })

    it('LW02 takes the window away under maintenance and closes an open one', async () => {
      await withShell(async (view, server) => {
        await view.flush(() => openLanguageWindow())
        expect(windowDialog()).not.toBeNull()

        await view.flush(() => server.protectedMode(true))
        expect(windowBody()).toBeNull()
        expect(hilosLanguageWindowView.get()).toBeNull()

        await view.flush(() => openLanguageWindow())
        expect(windowBody()).toBeNull()
      })
    })

    it('LW03 opens the simple view from "All languages…" and gives focus back to the icon on close', async () => {
      await withShell(async (view) => {
        const icon = byId(view.root, 'nav-language')
        await view.flush(() => icon.click())
        const menu = view.root.querySelector<HTMLElement>(
          '[data-id="nav-language-menu"]',
        )
        expect(shown(menu)).toBe(true)

        await view.flush(() => byId(view.root, 'nav-language-all').click())
        expect(shown(menu)).toBe(false)
        const opened = windowDialog()
        expect(opened?.getAttribute('aria-label')).toBe('Language')
        expect(document.activeElement).toBe(opened)
        expect(byId(document.body, 'language-window-full')).not.toBeNull()

        await view.flush(() =>
          byId(document.body, 'language-window-close').click(),
        )
        expect(windowBody()).toBeNull()
        expect(document.activeElement).toBe(byId(view.root, 'nav-language'))
      })
    })
  })
}
