// Shared LanguageMenu test cases across view layers.
import {
  HILOS_CONNECTION_STATUS_TEXT_ID,
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  hilosLanguageWindowView,
  hilosToasts,
  type HilosTabLanguage,
} from '@hilos/core/base'

import {
  byId,
  DEFAULT_AVAILABLE_LANGUAGES,
  DEFAULT_TAB_LANGUAGE,
  GERMAN_TAB_LANGUAGE,
  key,
  LANGUAGE_CHOICE_REFUSAL,
  shown,
  type LanguageMenuRunner,
  type LanguageMenuView,
  type WithLanguageMenu,
} from './languageMenuFixtures.js'

/** Russian for Ukraine, the tab language the server answers with after the choice. */
const RUSSIAN_TAB_LANGUAGE: HilosTabLanguage = {
  ...DEFAULT_TAB_LANGUAGE,
  languageId: 2,
  languageCode: 'ru',
  localeId: 3,
  localeCode: 'ru_UA',
}

/** What a refused, timed-out or dropped choice toasts, in the server's words or the lifecycle's. */
const FAILURE_MESSAGES = {
  fail: LANGUAGE_CHOICE_REFUSAL,
  timeout: 'The action timed out. Please try again.',
  disconnected:
    'The connection dropped before the action completed. Please try again.',
} as const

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

/** A deliberate focus move makes the later completion's focus return observable. */
function focusElsewhere(view: LanguageMenuView): HTMLButtonElement {
  const outside = view.root.appendChild(document.createElement('button'))
  outside.textContent = 'Elsewhere'
  outside.focus()

  return outside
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

        // Down arrow on toggle opens menu and focuses first item.
        // The focus lands on the next frame, so flush before reading it.
        await press(view, button, 'ArrowDown')
        await view.keyboardFlush()
        expect(shown(menu(view))).toBe(true)
        expect(document.activeElement).toBe(row(view, 'en'))

        // Escape closes menu and restores focus to toggle
        await press(view, row(view, 'en'), 'Escape')
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)

        // Up arrow on toggle opens menu and focuses last item.
        // The focus lands on the next frame, so flush before reading it.
        await press(view, button, 'ArrowUp')
        await view.keyboardFlush()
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

    it("C07 closes the menu on a row press, then sends that row's guest choice; All languages… sends nothing", async () => {
      await withLanguageMenu({}, async (view) => {
        const button = toggle(view)
        await click(view, button)
        expect(shown(menu(view))).toBe(true)

        await click(view, row(view, 'ru'))
        expect(shown(menu(view))).toBe(false)
        expect(button.getAttribute('aria-expanded')).toBe('false')
        expect(view.server.sendAction).toHaveBeenCalledExactlyOnceWith(
          'hilos_guest_language_choice',
          { languageId: 2, localeId: 3 },
          '1',
        )
        await view.update(() => view.server.reply('success'))
        await view.settle()
        expect(document.activeElement).toBe(button)

        await click(view, button)
        expect(shown(menu(view))).toBe(true)

        await click(view, row(view, 'all'))
        expect(hilosLanguageWindowView.get()).toBe('simple')
        expect(shown(menu(view))).toBe(false)
        expect(document.activeElement).toBe(button)
        expect(view.server.sendAction).toHaveBeenCalledOnce()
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

        // 8d: The wider replacement menu is placed before focus can scroll it.
        const popup = menu(view)!
        const english = row(view, 'en')
        english.focus()
        expect(document.activeElement).toBe(english)

        let measuredWidth: number | undefined
        popup.getBoundingClientRect = () => {
          measuredWidth = popup.contains(english) ? 160 : 290
          return new DOMRect(0, 0, measuredWidth, 60)
        }
        let widthAtFocus: number | undefined
        row(view, 'de').addEventListener(
          'focus',
          () => {
            widthAtFocus = measuredWidth
          },
          { once: true },
        )

        // Remove English
        await view.update(() =>
          server.languages([
            { id: 3, code: 'de', nativeName: 'Deutsch', locales: [] },
          ]),
        )
        expect(shown(menu(view))).toBe(true)
        expect(document.activeElement).toBe(row(view, 'de'))
        expect(widthAtFocus).toBe(290)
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

    it('C10 closes on sign-in, sign-out and impersonation start, and stays closed when it stops', async () => {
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

        // Impersonation start closes menu; the icon turns off with it.
        // Read the menu while it is open: a closed menu may be absent.
        await click(view, button)
        expect(shown(menu(view))).toBe(true)
        const opened = menu(view)
        await view.update(() => server.impersonate())
        expect(shown(menu(view))).toBe(false)
        expect(button.getAttribute('aria-expanded')).toBe('false')
        expect(button.disabled).toBe(true)
        expect(opened?.contains(document.activeElement)).toBe(false)

        // Impersonation stop leaves it closed and turns the icon back on
        await view.update(() => server.stopImpersonation())
        expect(shown(menu(view))).toBe(false)
        expect(button.getAttribute('aria-expanded')).toBe('false')
        expect(button.disabled).toBe(false)
        expect(view.server.sendAction).not.toHaveBeenCalled()
      })
    })

    it("C11 sends a signed-in person's choice to the account, the current row's too", async () => {
      await withLanguageMenu({ account: true }, async (view) => {
        const button = toggle(view)
        await click(view, button)
        await click(view, row(view, 'de'))
        expect(shown(menu(view))).toBe(false)
        expect(view.server.sendAction).toHaveBeenCalledExactlyOnceWith(
          'hilos_language_choice',
          { languageId: 3, localeId: null },
          '1',
        )
        await view.update(() => view.server.reply('success'))
        await view.settle()
        expect(document.activeElement).toBe(button)

        await click(view, button)
        await click(view, row(view, 'en'))
        expect(shown(menu(view))).toBe(false)
        expect(view.server.sendAction).toHaveBeenLastCalledWith(
          'hilos_language_choice',
          { languageId: 1, localeId: 1 },
          '2',
        )
        expect(view.server.sendAction).toHaveBeenCalledTimes(2)
      })
    })

    it('C12 holds the icon busy until the answer and moves the language only with the server frame', async () => {
      await withLanguageMenu({}, async (view) => {
        const { server } = view
        const button = toggle(view)
        await click(view, button)
        const ru = row(view, 'ru')
        const de = row(view, 'de')
        // Native clicks before the next redraw: only the first is sent.
        await view.update(() => {
          ru.click()
          de.click()
        })
        expect(server.sendAction).toHaveBeenCalledOnce()
        expect(shown(menu(view))).toBe(false)
        expect(button.disabled).toBe(true)
        expect(button.getAttribute('aria-busy')).toBe('true')
        expect(
          view.root.querySelector('[data-id="nav-language-loading"]'),
        ).toBeNull()

        await view.advance(299)
        expect(
          view.root.querySelector('[data-id="nav-language-loading"]'),
        ).toBeNull()
        await view.advance(1)
        const spinner = byId(view.root, 'nav-language-loading')
        expect(spinner.getAttribute('role')).toBe('status')
        expect(spinner.textContent?.trim()).toBe('Loading…')
        expect(button.contains(spinner)).toBe(true)
        expect(button.getAttribute('aria-label')).toBe('Language: English')

        // A key while the choice is in flight does not open the menu. The
        // frame flush is after the 300ms proof: a flush can spend a frame.
        await press(view, button, 'ArrowDown')
        await view.keyboardFlush()
        expect(shown(menu(view))).toBe(false)

        focusElsewhere(view)
        await view.update(() => server.reply('success'))
        await view.settle()
        expect(button.disabled).toBe(false)
        expect(button.hasAttribute('aria-busy')).toBe(false)
        expect(
          view.root.querySelector('[data-id="nav-language-loading"]'),
        ).toBeNull()
        expect(document.activeElement).toBe(button)
        expect(button.getAttribute('aria-label')).toBe('Language: English')
        expect(hilosToasts.toasts.get()).toEqual([])

        await view.update(() =>
          server.handshake(RUSSIAN_TAB_LANGUAGE, null, {
            languageId: 2,
            localeId: 3,
          }),
        )
        expect(button.getAttribute('aria-label')).toBe('Language: Русский')
        await click(view, button)
        expect(row(view, 'ru').getAttribute('aria-checked')).toBe('true')
        expect(row(view, 'en').getAttribute('aria-checked')).toBe('false')
        expect(server.sendAction).toHaveBeenCalledOnce()
      })
    })

    for (const outcome of ['fail', 'timeout', 'disconnected'] as const) {
      it(`C13 keeps the language on ${outcome} and says so in the action's toast`, async () => {
        await withLanguageMenu({ shell: true }, async (view) => {
          const { server } = view
          const button = toggle(view)
          await click(view, button)
          await click(view, row(view, 'ru'))
          expect(server.sendAction).toHaveBeenCalledOnce()
          focusElsewhere(view)

          if (outcome === 'fail') {
            await view.update(() => server.reply('fail'))
          } else if (outcome === 'timeout') {
            await view.advance(30_000)
          } else {
            await view.update(() => server.state('reconnecting'))
          }
          await view.settle()

          expect(hilosToasts.toasts.get()).toMatchObject([
            { message: FAILURE_MESSAGES[outcome], severity: 'error' },
          ])
          expect(shown(menu(view))).toBe(false)
          expect(button.hasAttribute('aria-busy')).toBe(false)
          expect(button.getAttribute('aria-label')).toBe('Language: English')
          if (outcome !== 'disconnected') {
            expect(button.disabled).toBe(false)
            expect(document.activeElement).toBe(button)
            await click(view, button)
            expect(row(view, 'en').getAttribute('aria-checked')).toBe('true')
          }
        })
      })
    }

    it('C14 turns the icon and rows off without a connection for a guest too, described by the connection status, and sends nothing', async () => {
      await withLanguageMenu({ shell: true }, async (view) => {
        const { server } = view
        await click(view, toggle(view))
        const opened = menu(view)
        const ru = row(view, 'ru')
        await view.update(() => {
          server.state('disconnected')
          // No framework flush between this raw frame and the stale click.
          ru.click()
        })
        expect(server.sendAction).not.toHaveBeenCalled()
        expect(menu(view)).toBe(opened)
        expect(toggle(view).disabled).toBe(true)
        expect(toggle(view).getAttribute('aria-describedby')).toBe(
          HILOS_CONNECTION_STATUS_TEXT_ID,
        )
        expect(
          view.root.querySelector(`#${HILOS_CONNECTION_STATUS_TEXT_ID}`),
        ).not.toBeNull()
        for (const code of ['en', 'ru', 'de']) {
          expect(row(view, code).disabled).toBe(true)
          expect(row(view, code).getAttribute('aria-describedby')).toBe(
            HILOS_CONNECTION_STATUS_TEXT_ID,
          )
        }

        await press(view, opened!, 'Escape')
        expect(shown(menu(view))).toBe(false)
        await press(view, toggle(view), 'ArrowDown')
        await view.keyboardFlush()
        expect(shown(menu(view))).toBe(false)
        expect(server.sendAction).not.toHaveBeenCalled()

        await view.update(() => server.state('connected'))
        expect(toggle(view).disabled).toBe(false)
        expect(toggle(view).getAttribute('aria-describedby')).toBeNull()
        await click(view, toggle(view))
        expect(row(view, 'ru').disabled).toBe(false)
        expect(row(view, 'ru').getAttribute('aria-describedby')).toBeNull()
      })
    })

    it('C15 keeps a takeover icon visible, natively disabled and described by the strip, refusing keyboard opening', async () => {
      await withLanguageMenu({ account: true }, async (view) => {
        await view.update(() => view.server.impersonate())
        expect(shown(toggle(view))).toBe(true)
        expect(toggle(view).disabled).toBe(true)
        expect(toggle(view).getAttribute('aria-describedby')).toBe(
          HILOS_IMPERSONATION_STRIP_TEXT_ID,
        )
        await press(view, toggle(view), 'ArrowDown')
        await view.keyboardFlush()
        expect(toggle(view).getAttribute('aria-expanded')).toBe('false')
        expect(shown(menu(view))).toBe(false)
        expect(view.server.sendAction).not.toHaveBeenCalled()
      })
    })
  })
}
