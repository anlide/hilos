// Angular mounting and lifecycle for the shared LanguageMenu scenarios.
import { ApplicationRef } from '@angular/core'
import { TestBed } from '@angular/core/testing'
import { HilosLanguageMenu } from '@hilos/angular/base'
import {
  HILOS_CONNECTION_STATUS_TEXT_ID,
  LANGUAGE_MENU_COPY,
} from '@hilos/core/base'
import { describe, expect, it, vi } from 'vitest'

import { registerLanguageMenuCases } from '../../test-support/languageMenuCases.js'
import {
  byId,
  DEFAULT_AVAILABLE_LANGUAGES,
  DEFAULT_TAB_LANGUAGE,
  GERMAN_TAB_LANGUAGE,
  key,
  shown,
  withLanguageMenuState,
  type WithLanguageMenu,
} from '../../test-support/languageMenuFixtures.js'
import { mountLayoutChrome } from './layoutChromeMount.js'

const withLanguageMenu: WithLanguageMenu = async (input, steps) => {
  await withLanguageMenuState(input, async (server) => {
    if (input.shell) {
      const shell = await mountLayoutChrome({
        connection: server.connection,
        nav: true,
      })
      try {
        await steps({
          root: shell.root,
          server,
          update: shell.flush,
          keyboardFlush: shell.flush,
          async settle() {
            await vi.advanceTimersByTimeAsync(0)
            await shell.flush()
          },
          async advance(milliseconds) {
            await vi.advanceTimersByTimeAsync(milliseconds)
            await shell.flush()
          },
          unmount: shell.unmount,
        })
      } finally {
        await shell.unmount()
      }

      return
    }

    const fixture = TestBed.createComponent(HilosLanguageMenu)
    const root = document.body.appendChild(document.createElement('div'))
    root.appendChild(fixture.nativeElement as HTMLElement)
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
        async keyboardFlush() {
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

registerLanguageMenuCases('Angular', { describe, it, expect }, withLanguageMenu)

// Angular retains the same component host while its toggle comes and goes.
describe('LanguageMenu Angular stable host', () => {
  it('L01 hides its host until the tab has a language', async () => {
    await withLanguageMenu({ shell: true, tabLanguage: null }, async (view) => {
      const host = view.root.querySelector<HTMLElement>('hilos-language-menu')!
      expect(host.isConnected).toBe(true)
      expect(shown(host)).toBe(false)

      await view.update(() => view.server.handshake(DEFAULT_TAB_LANGUAGE))

      expect(view.root.querySelector('hilos-language-menu')).toBe(host)
      expect(shown(host)).toBe(true)
      expect(byId(host, 'nav-language').getAttribute('aria-label')).toBe(
        'Language: English',
      )
    })
  })
})

const growingMenu = {
  shell: true,
  languages: DEFAULT_AVAILABLE_LANGUAGES.filter(
    ({ code }) => code !== GERMAN_TAB_LANGUAGE.languageCode,
  ),
  beforeMount: () => vi.stubGlobal('ResizeObserver', undefined),
}

function menuWidthAtFocus(
  menu: HTMLElement,
  target: HTMLElement,
): () => number | undefined {
  let measuredWidth: number | undefined
  vi.spyOn(menu, 'getBoundingClientRect').mockImplementation(() => {
    measuredWidth = menu.querySelector('[data-id="nav-language-option-de"]')
      ? 290
      : 160
    return new DOMRect(0, 0, measuredWidth, 60)
  })
  window.dispatchEvent(new Event('resize'))

  let widthAtFocus: number | undefined
  target.addEventListener(
    'focus',
    () => {
      widthAtFocus = measuredWidth
    },
    { once: true },
  )
  return () => widthAtFocus
}

describe('LanguageMenu Angular placement before focus', () => {
  it.each([
    ['ArrowDown', 'nav-language-option-en'],
    ['ArrowUp', 'nav-language-all'],
  ])(
    'places the updated menu before %s moves focus from the toggle',
    async (arrow, id) => {
      await withLanguageMenu(growingMenu, async (view) => {
        const toggle = byId(view.root, 'nav-language')
        toggle.focus()
        await view.update(() => toggle.click())
        expect(document.activeElement).toBe(toggle)

        const menu = view.root.querySelector<HTMLElement>('[role="menu"]')!
        const target = byId(menu, id)
        const widthAtFocus = menuWidthAtFocus(menu, target)
        await view.update(() => {
          view.server.languages(DEFAULT_AVAILABLE_LANGUAGES)
          key(toggle, arrow)
        })

        expect(document.activeElement).toBe(target)
        expect(widthAtFocus()).toBe(290)
      })
    },
  )
})

describe('LanguageMenu Angular connection focus', () => {
  it('moves focus from the open menu toggle to the menu on disconnect', async () => {
    await withLanguageMenu({ shell: true }, async (view) => {
      const toggle = byId(view.root, 'nav-language')
      const menu = () =>
        view.root.querySelector<HTMLElement>('[data-id="nav-language-menu"]')

      toggle.focus()
      await view.update(() => toggle.click())
      const opened = menu()
      expect(opened).not.toBeNull()
      expect(document.activeElement).toBe(toggle)

      await view.update(() => view.server.state('disconnected'))
      expect(toggle.disabled).toBe(true)
      expect(menu()).toBe(opened)
      expect(document.activeElement).toBe(opened)

      await view.update(() => key(document.activeElement!, 'Escape'))
      expect(menu()).toBeNull()
    })
  })

  it('keeps focus inside the open menu when a focused row becomes disabled', async () => {
    await withLanguageMenu({ shell: true }, async (view) => {
      const toggle = byId(view.root, 'nav-language')
      const menu = () =>
        view.root.querySelector<HTMLElement>('[data-id="nav-language-menu"]')
      const current = () => byId(view.root, 'nav-language-option-en')

      toggle.focus()
      await view.update(() => key(document.activeElement!, 'ArrowDown'))
      expect(document.activeElement).toBe(current())

      await view.update(() => view.server.state('disconnected'))
      expect(current().disabled).toBe(true)
      expect(document.activeElement).toBe(menu())
      expect(menu()?.getAttribute('aria-label')).toBe(LANGUAGE_MENU_COPY.menu)
      expect(menu()?.getAttribute('aria-describedby')).toBe(
        HILOS_CONNECTION_STATUS_TEXT_ID,
      )
      expect(menu()?.tabIndex).toBe(-1)

      await view.update(() => key(document.activeElement!, 'Escape'))
      expect(menu()).toBeNull()

      await view.update(() => view.server.state('connected'))
      expect(toggle.disabled).toBe(false)
      toggle.focus()
      await view.update(() => key(document.activeElement!, 'ArrowDown'))
      expect(document.activeElement).toBe(current())

      const outside = view.root.appendChild(document.createElement('button'))
      outside.textContent = 'Elsewhere'
      outside.focus()
      await view.update(() => view.server.state('disconnected'))
      expect(menu()).not.toBeNull()
      expect(document.activeElement).toBe(outside)
      expect(view.server.sendAction).not.toHaveBeenCalled()
    })
  })

  it.each(['nav-language', 'nav-language-option-en'])(
    'places the updated menu before disconnect moves focus from %s',
    async (id) => {
      await withLanguageMenu(growingMenu, async (view) => {
        const toggle = byId(view.root, 'nav-language')
        await view.update(() => toggle.click())

        const menu = view.root.querySelector<HTMLElement>('[role="menu"]')!
        const source = byId(view.root, id)
        source.focus()
        const widthAtFocus = menuWidthAtFocus(menu, menu)
        await view.update(() =>
          view.server.languages(DEFAULT_AVAILABLE_LANGUAGES),
        )
        expect(shown(byId(menu, 'nav-language-option-de'))).toBe(true)
        expect(document.activeElement).toBe(source)

        await view.update(() => {
          view.server.state('disconnected')
          expect(document.activeElement).toBe(menu)
          expect(widthAtFocus()).toBe(290)
        })
        expect(source.disabled).toBe(true)
      })
    },
  )

  it.each(['click', 'ArrowDown'] as const)(
    'focuses the named menu when the connection drops before the %s opening renders',
    async (activation) => {
      await withLanguageMenu({ shell: true }, async (view) => {
        const toggle = byId(view.root, 'nav-language')
        const menu = () =>
          view.root.querySelector<HTMLElement>('[data-id="nav-language-menu"]')

        await view.update(() => {
          toggle.focus()
          if (activation === 'click') {
            toggle.click()
          } else {
            key(document.activeElement!, activation)
          }
          expect(menu()).toBeNull()
          view.server.state('reconnecting')
        })

        const opened = menu()
        expect(toggle.disabled).toBe(true)
        expect(opened?.getAttribute('role')).toBe('menu')
        expect(opened?.getAttribute('aria-label')).toBe(LANGUAGE_MENU_COPY.menu)
        expect(opened?.getAttribute('aria-describedby')).toBe(
          HILOS_CONNECTION_STATUS_TEXT_ID,
        )
        expect(document.activeElement).toBe(opened)

        await view.update(() => key(document.activeElement!, 'Escape'))
        expect(menu()).toBeNull()
      })
    },
  )

  it.each([
    'while connected',
    'before disconnect',
    'after disconnect',
  ] as const)(
    'keeps focus on the theme toggle when it receives focus %s before the menu renders',
    async (timing) => {
      await withLanguageMenu({ shell: true }, async (view) => {
        const toggle = byId(view.root, 'nav-language')
        const theme = byId(view.root, 'nav-theme')

        await view.update(() => {
          toggle.focus()
          key(document.activeElement!, 'ArrowDown')
          if (timing === 'after disconnect') view.server.state('reconnecting')
          theme.focus()
          if (timing === 'before disconnect') view.server.state('reconnecting')
        })

        expect(toggle.getAttribute('aria-expanded')).toBe('true')
        expect(theme.disabled).toBe(false)
        expect(document.activeElement).toBe(theme)
        expect(view.server.sendAction).not.toHaveBeenCalled()
      })
    },
  )

  it('discards a pending Arrow focus when an outside click closes the menu before it reopens', async () => {
    await withLanguageMenu({ shell: true }, async (view) => {
      const toggle = byId(view.root, 'nav-language')

      await view.update(() => {
        toggle.focus()
        key(document.activeElement!, 'ArrowUp')
        view.root.click()
        toggle.click()
      })

      expect(toggle.getAttribute('aria-expanded')).toBe('true')
      expect(document.activeElement).toBe(toggle)
    })
  })
})
