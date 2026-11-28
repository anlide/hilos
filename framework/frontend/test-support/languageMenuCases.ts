// Shared LanguageMenu test cases across view layers.
import { hilosLanguageWindowView } from '@hilos/core/base'

import {
  byId,
  DEFAULT_AVAILABLE_LANGUAGES,
  DEFAULT_TAB_LANGUAGE,
  GERMAN_TAB_LANGUAGE,
  key,
  shown,
  type LanguageMenuRunner,
  type LanguageMenuView,
  type WithLanguageMenu,
} from './languageMenuFixtures.js'

function toggle(view: LanguageMenuView): HTMLButtonElement {
  return byId(view.root, 'nav-language')
}

function menu(view: LanguageMenuView): HTMLElement | null {
  return view.root.querySelector('[data-id="nav-language-menu"]')
}

function row(view: LanguageMenuView, code: string): HTMLButtonElement {
  return byId(
    view.root,
    code === 'all' ? 'nav-language-all' : `nav-language-option-${code}`,
  )
}

async function click(
  view: LanguageMenuView,
  target: HTMLElement,
): Promise<void> {
  await view.update(() => target.click())
}

async function press(
  view: LanguageMenuView,
  target: Element,
  name: string,
): Promise<void> {
  await view.update(() => key(target, name))
}

export function registerLanguageMenuCases(
  sdk: string,
  runner: LanguageMenuRunner,
  withLanguageMenu: WithLanguageMenu,
): void {
  const { describe, it, expect } = runner

  describe(`LanguageMenu on ${sdk}`, () => {
    it('C01 does not render without tab language and hides under maintenance', async () => {
      await withLanguageMenu({ tabLanguage: null }, async (view) => {
        expect(view.root.querySelector('[data-id="nav-language"]')).toBeNull()
      })

      await withLanguageMenu({ shell: true }, async (view) => {
        const { server } = view
        expect(
          view.root.querySelector('[data-id="nav-language"]'),
        ).not.toBeNull()

        await view.update(() => server.protectedMode(true))
        expect(view.root.querySelector('[data-id="nav-language"]')).toBeNull()

        await view.update(() => server.protectedMode(false))
        expect(
          view.root.querySelector('[data-id="nav-language"]'),
        ).not.toBeNull()
      })
    })

    it('C02 renders "Language: English" accessible name for guest and signed-in user', async () => {
      await withLanguageMenu({ account: false }, async (view) => {
        const button = toggle(view)
        expect(button.getAttribute('aria-label')).toBe('Language: English')
        expect(button.getAttribute('title')).toBe('Language: English')
        expect(button.getAttribute('aria-haspopup')).toBe('menu')
        expect(button.getAttribute('aria-expanded')).toBe('false')
      })

      await withLanguageMenu({ account: true }, async (view) => {
        const button = toggle(view)
        expect(button.getAttribute('aria-label')).toBe('Language: English')
        expect(button.getAttribute('title')).toBe('Language: English')
      })
    })

    it('C03 mounts in the shell outside the collapsible nav panel', async () => {
      await withLanguageMenu({ shell: true }, async (view) => {
        const button = toggle(view)
        const panel = view.root.querySelector('[data-id="nav-panel"]')
        expect(panel).not.toBeNull()
        expect(button.closest('[data-id="nav-panel"]')).toBeNull()
      })
    })

    it('C04 shows current option checked, suggestions without uk, and all languages item', async () => {
      await withLanguageMenu({}, async (view) => {
        const button = toggle(view)
        await click(view, button)

        expect(button.getAttribute('aria-expanded')).toBe('true')
        expect(shown(menu(view))).toBe(true)

        const current = row(view, 'en')
        expect(current.getAttribute('role')).toBe('menuitemradio')
        expect(current.getAttribute('aria-checked')).toBe('true')
        expect(current.classList.contains('active')).toBe(true)
        expect(current.querySelector('i.bi-check2')).not.toBeNull()

        const ru = row(view, 'ru')
        expect(ru.getAttribute('role')).toBe('menuitemradio')
        expect(ru.getAttribute('aria-checked')).toBe('false')
        expect(ru.classList.contains('active')).toBe(false)
        expect(ru.querySelector('i.bi-check2')).toBeNull()

        const de = row(view, 'de')
        expect(de.getAttribute('role')).toBe('menuitemradio')
        expect(de.getAttribute('aria-checked')).toBe('false')
        expect(de.classList.contains('active')).toBe(false)
        expect(de.querySelector('i.bi-check2')).toBeNull()

        expect(
          view.root.querySelector('[data-id="nav-language-option-uk"]'),
        ).toBeNull()

        expect(
          view.root.querySelector('.dropdown-divider[role="separator"]'),
        ).not.toBeNull()

        const all = row(view, 'all')
        expect(all.getAttribute('role')).toBe('menuitem')
        expect(all.textContent?.trim()).toBe('All languages…')
      })
    })

    it('C05 provides lang on native names, aria-hidden flags and stubs, and visually hidden region', async () => {
      await withLanguageMenu({}, async (view) => {
        await click(view, toggle(view))

        const ru = row(view, 'ru')
        const ruName = ru.querySelector('span[lang="ru"]')
        expect(ruName).not.toBeNull()
        expect(ruName?.textContent).toBe('Русский')

        const ruFlag = ru.querySelector('span[aria-hidden="true"]')
        expect(ruFlag).not.toBeNull()
        expect(ruFlag?.textContent).toBe('🇺🇦')
        expect(ruFlag?.classList.contains('invisible')).toBe(false)

        const ruRegion = ru.querySelector('span.visually-hidden')
        expect(ruRegion).not.toBeNull()
        expect(ruRegion?.textContent).toBe(', Ukraine')

        const de = row(view, 'de')
        const deName = de.querySelector('span[lang="de"]')
        expect(deName).not.toBeNull()
        expect(deName?.textContent).toBe('Deutsch')

        const deStub = de.querySelector('span[aria-hidden="true"]')
        expect(deStub).not.toBeNull()
        expect(deStub?.classList.contains('invisible')).toBe(true)
        expect(de.querySelector('span.visually-hidden')).toBeNull()
      })
    })

    it('C06 supports keyboard navigation and outside click', async () => {
      await withLanguageMenu({}, async (view) => {
        const button = toggle(view)
        button.focus()

        // Down arrow on toggle opens menu and focuses first item
        await press(view, button, 'ArrowDown')
        expect(shown(menu(view))).toBe(true)
        expect(document.activeElement).toBe(row(view, 'en'))

        // Escape closes menu and restores focus to toggle
        await press(view, row(view, 'en'), 'Escape')
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)

        // Up arrow on toggle opens menu and focuses last item
        await press(view, button, 'ArrowUp')
        expect(shown(menu(view))).toBe(true)
        expect(document.activeElement).toBe(row(view, 'all'))

        // ArrowDown wraps from last to first
        await press(view, row(view, 'all'), 'ArrowDown')
        expect(document.activeElement).toBe(row(view, 'en'))

        // ArrowDown moves to next
        await press(view, row(view, 'en'), 'ArrowDown')
        expect(document.activeElement).toBe(row(view, 'ru'))

        // End moves to last
        await press(view, row(view, 'ru'), 'End')
        expect(document.activeElement).toBe(row(view, 'all'))

        // ArrowUp moves to previous
        await press(view, row(view, 'all'), 'ArrowUp')
        expect(document.activeElement).toBe(row(view, 'de'))

        // Home moves to first
        await press(view, row(view, 'de'), 'Home')
        expect(document.activeElement).toBe(row(view, 'en'))

        // ArrowUp wraps from first to last
        await press(view, row(view, 'en'), 'ArrowUp')
        expect(document.activeElement).toBe(row(view, 'all'))

        // Outside click closes menu
        const outside = document.createElement('button')
        view.root.appendChild(outside)
        await click(view, outside)
        expect(shown(menu(view))).toBe(false)
        outside.remove()
      })
    })

    it('C07 closes on row click without dispatching actions or mutating browser state', async () => {
      await withLanguageMenu({}, async (view) => {
        const button = toggle(view)
        await click(view, button)
        expect(shown(menu(view))).toBe(true)

        await click(view, row(view, 'ru'))
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)
        expect(view.server.sendAction).not.toHaveBeenCalled()

        await click(view, button)
        expect(shown(menu(view))).toBe(true)

        await click(view, row(view, 'all'))
        expect(hilosLanguageWindowView.get()).toBe('simple')
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)
        expect(view.server.sendAction).not.toHaveBeenCalled()
      })
    })

    it('C08 keeps menu open across live group frames, handshake responses and languagechange', async () => {
      await withLanguageMenu({}, async (view) => {
        const { server } = view
        await click(view, toggle(view))
        expect(shown(menu(view))).toBe(true)

        // 8a: Group frame update
        const updatedLanguages = [
          ...DEFAULT_AVAILABLE_LANGUAGES,
          {
            id: 4,
            code: 'fr',
            nativeName: 'Français',
            locales: [],
          },
        ]
        await view.update(() => server.languages(updatedLanguages))
        expect(shown(menu(view))).toBe(true)

        // 8b: Handshake response with new tabLanguage
        await view.update(() => server.handshake(GERMAN_TAB_LANGUAGE))
        expect(shown(menu(view))).toBe(true)
        expect(toggle(view).getAttribute('aria-label')).toBe(
          'Language: Deutsch',
        )
        const deRow = row(view, 'de')
        expect(deRow.getAttribute('aria-checked')).toBe('true')
        expect(deRow.classList.contains('active')).toBe(true)
        expect(deRow.querySelector('i.bi-check2')).not.toBeNull()

        // 8c: System languagechange
        await view.update(() => server.browserLanguages(['es', 'en-US']))
        expect(shown(menu(view))).toBe(true)

        // 8d: Focused option disappears when language removed -> focus moves to first
        row(view, 'en').focus()
        expect(document.activeElement).toBe(row(view, 'en'))

        // Remove English
        await view.update(() =>
          server.languages([
            { id: 3, code: 'de', nativeName: 'Deutsch', locales: [] },
          ]),
        )
        expect(shown(menu(view))).toBe(true)
        expect(document.activeElement).toBe(row(view, 'de'))
      })
    })

    it('C09 closes and resets when icon disappears and reappears', async () => {
      await withLanguageMenu({}, async (view) => {
        const { server } = view
        await click(view, toggle(view))
        expect(shown(menu(view))).toBe(true)

        // Icon disappears when tabLanguage becomes null
        await view.update(() => server.handshake(null))
        expect(view.root.querySelector('[data-id="nav-language"]')).toBeNull()

        // Icon comes back
        await view.update(() => server.handshake(DEFAULT_TAB_LANGUAGE))
        const button = toggle(view)
        expect(button).not.toBeNull()
        expect(button.getAttribute('aria-expanded')).toBe('false')
        expect(shown(menu(view))).toBe(false)
      })
    })

    it('C10 closes on sign-in, sign-out, and impersonation start/stop', async () => {
      await withLanguageMenu({ account: false }, async (view) => {
        const { server } = view
        const button = toggle(view)

        // Sign in closes menu
        await click(view, button)
        expect(shown(menu(view))).toBe(true)
        await view.update(() => server.handshake(DEFAULT_TAB_LANGUAGE, 2))
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)

        // Sign out closes menu
        await click(view, button)
        expect(shown(menu(view))).toBe(true)
        await view.update(() => server.handshake(DEFAULT_TAB_LANGUAGE, null))
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)

        // Impersonation start closes menu
        await click(view, button)
        expect(shown(menu(view))).toBe(true)
        await view.update(() => server.impersonate())
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)

        // Impersonation stop closes menu
        await click(view, button)
        expect(shown(menu(view))).toBe(true)
        await view.update(() => server.stopImpersonation())
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)
      })
    })
  })
}
