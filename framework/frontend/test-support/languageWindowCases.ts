// Shared LanguageWindow test cases across view layers.
import {
  closeLanguageWindow,
  hilosLanguageWindowView,
  hilosToasts,
  openLanguageWindow,
  showLanguageWindowView,
} from '@hilos/core/base'

import {
  byId,
  DEFAULT_TAB_LANGUAGE,
  GERMAN_TAB_LANGUAGE,
  key,
  LANGUAGE_CHOICE_REFUSAL,
} from './languageMenuFixtures.js'
import {
  WINDOW_LANGUAGES,
  type LanguageWindowRunner,
  type LanguageWindowView,
  type WithLanguageWindow,
} from './languageWindowFixtures.js'

/** The window's body; the dialog around it stands in the document's body. */
function body(): HTMLElement | null {
  return document.querySelector('[data-id="language-window"]')
}

function dialog(): HTMLElement | null {
  return body()?.closest<HTMLElement>('[role="dialog"]') ?? null
}

function openDialog(): HTMLElement {
  const opened = dialog()
  if (opened === null) {
    throw new Error('The language window is not open')
  }

  return opened
}

function part(id: string): HTMLButtonElement {
  return byId(document.body, id)
}

function maybe(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function ids(prefix: string): string[] {
  return Array.from(
    document.querySelectorAll(`[data-id^="${prefix}"]`),
    (element) => element.getAttribute('data-id') ?? '',
  )
}

function headings(): string[] {
  return Array.from(
    body()?.querySelectorAll('h6') ?? [],
    (heading) => heading.textContent?.trim() ?? '',
  )
}

/** The text a screen reader reads for an element, without the hidden decoration. */
function readText(element: Element): string {
  const copy = element.cloneNode(true) as Element
  copy.querySelectorAll('[aria-hidden="true"]').forEach((node) => node.remove())

  return (copy.textContent ?? '').replace(/\s+/g, ' ').trim()
}

async function open(view: LanguageWindowView): Promise<void> {
  await view.update(() => openLanguageWindow())
}

/** Open the window from a button that holds focus, as the header icon does. */
async function openFrom(view: LanguageWindowView): Promise<HTMLButtonElement> {
  const opener = view.root.appendChild(document.createElement('button'))
  opener.textContent = 'Opener'
  opener.focus()
  await open(view)

  return opener
}

/** Every way a person closes the window: the ×, Close, Escape and the backdrop. */
async function tryClosing(view: LanguageWindowView): Promise<void> {
  await view.update(() => {
    part('modal-close').click()
    part('language-window-close').click()
    key(openDialog(), 'Escape')
    openDialog().click()
  })
}

/** The state marker of the open window, or null when there is none. */
function marker(): string | null {
  return (
    maybe('hilos-language-window-state')?.getAttribute('data-state') ?? null
  )
}

/**
 * Whether a disabled fieldset around the element turns it off. happy-dom
 * matches `:disabled` on an element's own attribute only, so the lock a
 * fieldset gives is read off the fieldset itself.
 *
 * @param element The control to read.
 */
function locked(element: Element): boolean {
  return element.closest('fieldset[disabled]') !== null
}

async function click(
  view: LanguageWindowView,
  target: HTMLElement,
): Promise<void> {
  await view.update(() => {
    target.focus()
    target.click()
  })
}

export function registerLanguageWindowCases(
  sdk: string,
  runner: LanguageWindowRunner,
  withLanguageWindow: WithLanguageWindow,
): void {
  const { describe, it, expect } = runner

  describe(`LanguageWindow on ${sdk}`, () => {
    it('W01 draws nothing until the window is opened, then a dialog named Language with focus on itself', async () => {
      await withLanguageWindow({}, async (view) => {
        expect(body()).toBeNull()
        expect(document.querySelector('[role="dialog"]')).toBeNull()

        await open(view)
        const opened = openDialog()
        expect(opened.getAttribute('aria-modal')).toBe('true')
        expect(opened.getAttribute('aria-label')).toBe('Language')
        expect(document.activeElement).toBe(opened)
      })
    })

    it('W02 lists the browser suggestions and the languages in the simple view', async () => {
      await withLanguageWindow({}, async (view) => {
        await open(view)

        expect(headings()).toEqual([
          'Suggested by your browser',
          'All languages',
        ])
        expect(ids('language-window-suggestion-')).toEqual([
          'language-window-suggestion-ru',
          'language-window-suggestion-en',
          'language-window-suggestion-de',
        ])
        expect(ids('language-window-language-')).toEqual([
          'language-window-language-en',
          'language-window-language-ru',
          'language-window-language-de',
          'language-window-language-pt',
        ])
        expect(maybe('language-window-suggestion-uk')).toBeNull()

        const ru = part('language-window-suggestion-ru')
        expect(ru.querySelector('[lang="ru"]')?.textContent).toBe('Русский')
        expect(readText(ru)).toContain('Ukraine')
        const ruFlag = ru.querySelector('[aria-hidden="true"]')
        expect(ruFlag?.textContent).toBe('🇺🇦')
        expect(readText(part('language-window-suggestion-en'))).toContain(
          'United States',
        )
        const de = part('language-window-suggestion-de')
        expect(readText(de)).toBe('Deutsch')
        expect(de.querySelector('[aria-hidden="true"]')).not.toBeNull()

        // The tab's language is marked without a region: no suggestion is it.
        for (const code of ['ru', 'en', 'de']) {
          expect(
            part(`language-window-suggestion-${code}`).hasAttribute(
              'aria-current',
            ),
          ).toBe(false)
        }
        const en = part('language-window-language-en')
        expect(en.getAttribute('aria-current')).toBe('true')
        expect(en.querySelector('[lang="en"]')?.textContent).toBe('English')
        expect(en.querySelector('[aria-hidden="true"]')).not.toBeNull()
        expect(readText(en)).toBe('English')
        for (const code of ['ru', 'de', 'pt']) {
          const row = part(`language-window-language-${code}`)
          expect(row.hasAttribute('aria-current')).toBe(false)
          expect(row.querySelector(`[lang="${code}"]`)).not.toBeNull()
          expect(row.querySelector('[aria-hidden="true"]')).toBeNull()
        }
      })
    })

    it("W03 marks the person's choice — a variant, the language alone — and the tab's language when the choice is not available", async () => {
      await withLanguageWindow(
        { tabLanguage: GERMAN_TAB_LANGUAGE },
        async (view) => {
          const { server } = view
          await open(view)

          // Nothing chosen: the tab's language, without a region.
          expect(
            part('language-window-suggestion-de').getAttribute('aria-current'),
          ).toBe('true')
          expect(
            part('language-window-suggestion-ru').hasAttribute('aria-current'),
          ).toBe(false)
          expect(
            part('language-window-language-de').getAttribute('aria-current'),
          ).toBe('true')
          expect(
            part('language-window-language-en').hasAttribute('aria-current'),
          ).toBe(false)

          // A variant: the one suggestion that is exactly it, and its language.
          await view.update(() =>
            server.handshake(
              {
                ...DEFAULT_TAB_LANGUAGE,
                languageId: 2,
                languageCode: 'ru',
                localeId: 20,
                localeCode: 'ru_UA',
              },
              null,
              { languageId: 2, localeId: 20 },
            ),
          )
          expect(
            part('language-window-suggestion-ru').getAttribute('aria-current'),
          ).toBe('true')
          expect(
            part('language-window-suggestion-de').hasAttribute('aria-current'),
          ).toBe(false)
          const ru = part('language-window-language-ru')
          expect(ru.getAttribute('aria-current')).toBe('true')
          expect(readText(ru)).toContain('Ukraine')
          expect(
            part('language-window-language-de').hasAttribute('aria-current'),
          ).toBe(false)
          await click(view, part('language-window-full'))
          expect(
            part('language-window-variant-ru_UA').getAttribute('aria-pressed'),
          ).toBe('true')
          expect(
            part('language-window-variant-ru_RU').getAttribute('aria-pressed'),
          ).toBe('false')
          expect(readText(part('language-window-row-ru'))).not.toContain(
            'selected, default region',
          )

          // The language alone: no variant pressed, "default region" read out.
          await view.update(() =>
            server.handshake(
              { ...DEFAULT_TAB_LANGUAGE, localeId: 11, localeCode: 'en_US' },
              null,
              { languageId: 1, localeId: null },
            ),
          )
          expect(readText(part('language-window-row-en'))).toContain(
            'selected, default region',
          )
          for (const variant of ['en', 'en_US', 'ru_UA']) {
            expect(
              part(`language-window-variant-${variant}`).getAttribute(
                'aria-pressed',
              ),
            ).toBe('false')
          }

          // A region no longer offered: the language alone.
          await view.update(() =>
            server.handshake(
              { ...GERMAN_TAB_LANGUAGE, languageId: 2, languageCode: 'ru' },
              null,
              { languageId: 2, localeId: 99 },
            ),
          )
          expect(readText(part('language-window-row-ru'))).toContain(
            'selected, default region',
          )

          // The group loses the switched-off language and the handshake
          // moves the tab to German. The stored choice is still Russian.
          await view.update(() => {
            server.languages(
              WINDOW_LANGUAGES.filter((language) => language.code !== 'ru'),
            )
            server.handshake(GERMAN_TAB_LANGUAGE)
          })
          expect(maybe('language-window-row-ru')).toBeNull()
          expect(maybe('language-window-suggestion-ru')).toBeNull()
          expect(readText(part('language-window-row-de'))).toContain(
            'selected, default region',
          )
          await click(view, part('language-window-simple'))
          expect(
            part('language-window-language-de').getAttribute('aria-current'),
          ).toBe('true')
          expect(
            part('language-window-suggestion-de').getAttribute('aria-current'),
          ).toBe('true')
          expect(view.server.sendAction).not.toHaveBeenCalled()
        },
      )
    })

    it('W04 draws one list without the suggestions heading when the browser names no available language', async () => {
      await withLanguageWindow(
        { browserLanguages: ['uk', 'fr-FR'] },
        async (view) => {
          await open(view)

          expect(headings()).toEqual(['All languages'])
          expect(ids('language-window-suggestion-')).toEqual([])
          const rows = ids('language-window-language-').map(part)
          expect(rows).toHaveLength(4)
          expect(new Set(rows.map((row) => row.parentElement)).size).toBe(1)
        },
      )
    })

    it('W05 moves to the full view with the regions of each language and focus on the dialog', async () => {
      await withLanguageWindow({}, async (view) => {
        await open(view)
        await click(view, part('language-window-full'))
        await view.settle()

        const opened = openDialog()
        expect(opened.getAttribute('aria-label')).toBe('Language and region')
        expect(document.activeElement).toBe(opened)
        expect(document.activeElement).not.toBe(document.body)
        expect(document.querySelectorAll('[role="dialog"]')).toHaveLength(1)
        expect(ids('language-window-row-')).toEqual([
          'language-window-row-en',
          'language-window-row-ru',
          'language-window-row-de',
          'language-window-row-pt',
        ])

        const en = part('language-window-row-en')
        const group = en.querySelector('[role="group"]')
        const nameId = group?.getAttribute('aria-labelledby') ?? ''
        expect(nameId).not.toBe('')
        const name = document.getElementById(nameId)
        expect(name?.textContent).toBe('English')
        expect(name?.getAttribute('lang')).toBe('en')
        expect(readText(en)).toContain('English, selected, default region')
        expect(ids('language-window-variant-en')).toEqual([
          'language-window-variant-en',
          'language-window-variant-en_US',
        ])
        expect(readText(part('language-window-variant-en'))).toBe('No region')
        expect(readText(part('language-window-variant-en_US'))).toBe(
          'United States',
        )
        for (const variant of ['en', 'en_US']) {
          expect(
            part(`language-window-variant-${variant}`).getAttribute(
              'aria-pressed',
            ),
          ).toBe('false')
        }

        const ru = part('language-window-row-ru')
        expect(
          document
            .getElementById(
              ru
                .querySelector('[role="group"]')
                ?.getAttribute('aria-labelledby') ?? '',
            )
            ?.getAttribute('lang'),
        ).toBe('ru')
        expect(ids('language-window-variant-ru')).toEqual([
          'language-window-variant-ru_UA',
          'language-window-variant-ru_RU',
        ])
        expect(readText(ru)).not.toContain('No region')
        expect(readText(ru)).not.toContain('selected, default region')

        expect(readText(part('language-window-variant-de'))).toBe('No region')

        const pt = part('language-window-row-pt')
        expect(pt.querySelector('button')).toBeNull()
        expect(pt.querySelector('[role="group"]')).toBeNull()
        expect(readText(part('language-window-no-regions-pt'))).toBe(
          'No regions',
        )
      })
    })

    it('W06 goes back with Simpler, and every close leaves the next opening simple', async () => {
      await withLanguageWindow({}, async (view) => {
        await open(view)
        await click(view, part('language-window-full'))
        await click(view, part('language-window-simple'))
        await view.settle()

        expect(dialog()?.getAttribute('aria-label')).toBe('Language')
        expect(document.activeElement).toBe(dialog())
        expect(ids('language-window-language-')).toHaveLength(4)
        expect(ids('language-window-row-')).toEqual([])

        await click(view, part('language-window-close'))
        expect(body()).toBeNull()
        expect(hilosLanguageWindowView.get()).toBeNull()

        await open(view)
        await click(view, part('language-window-full'))
        const opened = openDialog()
        await view.update(() => key(opened, 'Escape'))
        expect(body()).toBeNull()
        expect(hilosLanguageWindowView.get()).toBeNull()

        await open(view)
        expect(dialog()?.getAttribute('aria-label')).toBe('Language')
        expect(maybe('language-window-full')).not.toBeNull()
      })
    })

    it('W07 sends a press in the simple view, closes on its success with focus to the opener, and writes nothing to the browser', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        const cookie = document.cookie

        let opener = await openFrom(view)
        await click(view, part('language-window-language-ru'))
        expect(server.sendAction).toHaveBeenCalledExactlyOnceWith(
          'hilos_guest_language_choice',
          { languageId: 2, localeId: null },
          '1',
        )
        expect(body()).not.toBeNull()
        await view.update(() => server.reply('success'))
        await view.settle()
        expect(body()).toBeNull()
        expect(hilosLanguageWindowView.get()).toBeNull()
        expect(document.activeElement).toBe(opener)

        opener = await openFrom(view)
        await click(view, part('language-window-suggestion-ru'))
        expect(server.sendAction).toHaveBeenLastCalledWith(
          'hilos_guest_language_choice',
          { languageId: 2, localeId: 20 },
          '2',
        )
        await view.update(() => server.reply('success'))
        await view.settle()
        expect(body()).toBeNull()
        expect(document.activeElement).toBe(opener)

        // The same choice again is an ordinary success: the window closes.
        opener = await openFrom(view)
        await click(view, part('language-window-language-en'))
        expect(server.sendAction).toHaveBeenLastCalledWith(
          'hilos_guest_language_choice',
          { languageId: 1, localeId: null },
          '3',
        )
        await view.update(() => server.reply('success'))
        await view.settle()
        expect(body()).toBeNull()
        expect(document.activeElement).toBe(opener)

        expect(server.sendAction).toHaveBeenCalledTimes(3)
        expect(server.storageWrites).toEqual([])
        expect(document.cookie).toBe(cookie)
        expect(hilosToasts.toasts.get()).toEqual([])
      })
    })

    it('W08 redraws the open window from live frames and keeps its view', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        await open(view)
        await click(view, part('language-window-full'))

        // A new region for a language that had none.
        await view.update(() =>
          server.languages(
            WINDOW_LANGUAGES.map((language) =>
              language.code === 'pt'
                ? {
                    ...language,
                    locales: [
                      {
                        id: 40,
                        code: 'pt_BR',
                        countryCode: 'br',
                        countryName: 'Brazil',
                      },
                    ],
                  }
                : language,
            ),
          ),
        )
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')
        expect(readText(part('language-window-variant-pt_BR'))).toBe('Brazil')
        expect(maybe('language-window-no-regions-pt')).toBeNull()

        // Another tab language from a new handshake answer.
        await view.update(() => server.handshake(GERMAN_TAB_LANGUAGE))
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')
        expect(readText(part('language-window-row-de'))).toContain(
          'selected, default region',
        )
        expect(readText(part('language-window-row-en'))).not.toContain(
          'selected, default region',
        )

        // The browser asks for other languages.
        await view.update(() => server.browserLanguages(['de-CH']))
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')
        expect(ids('language-window-suggestion-')).toEqual([
          'language-window-suggestion-de',
        ])

        // The tab loses its language and gets it back.
        await view.update(() => server.handshake(null))
        expect(readText(openDialog())).not.toContain('selected, default region')
        await view.update(() => server.handshake(DEFAULT_TAB_LANGUAGE))
        expect(readText(part('language-window-row-en'))).toContain(
          'selected, default region',
        )
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')
      })
    })

    it('W09 keeps focus in the dialog when the focused row goes away', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        await open(view)
        const ru = part('language-window-language-ru')
        ru.focus()
        expect(document.activeElement).toBe(ru)

        await view.update(() =>
          server.languages(
            WINDOW_LANGUAGES.filter((language) => language.code !== 'ru'),
          ),
        )
        await view.settle()

        expect(maybe('language-window-language-ru')).toBeNull()
        expect(dialog()).not.toBeNull()
        expect(document.activeElement).toBe(dialog())
      })
    })

    it('W10 shows a labelled skeleton until the list arrives, then fills itself', async () => {
      await withLanguageWindow({ languages: null }, async (view) => {
        await open(view)

        const status = body()?.querySelector('[role="status"]')
        expect(status?.textContent?.trim()).toBe('Loading languages')
        expect(ids('language-window-language-')).toEqual([])
        expect(maybe('language-window-close')).not.toBeNull()

        await view.update(() => view.server.languages(WINDOW_LANGUAGES))
        expect(body()?.querySelector('[role="status"]')).toBeNull()
        expect(ids('language-window-language-')).toHaveLength(4)
      })
    })
    it('W11 locks the body while the write is out, closes by nothing, and puts the deferred spinner on the pressed row', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        const opener = await openFrom(view)
        const ru = part('language-window-language-ru')
        await click(view, ru)
        await click(view, part('language-window-language-de'))
        expect(server.sendAction).toHaveBeenCalledOnce()

        expect(ru.getAttribute('aria-busy')).toBe('true')
        for (const id of [
          'language-window-language-en',
          'language-window-language-de',
          'language-window-suggestion-ru',
        ]) {
          expect(part(id).hasAttribute('aria-busy')).toBe(false)
        }
        for (const id of ids('language-window-language-').concat(
          ids('language-window-suggestion-'),
        )) {
          expect(locked(part(id))).toBe(true)
        }
        expect(part('language-window-close').disabled).toBe(true)
        expect(part('language-window-full').disabled).toBe(true)

        await tryClosing(view)
        expect(body()).not.toBeNull()
        expect(hilosLanguageWindowView.get()).toBe('simple')
        expect(marker()).toBe('ready')

        await view.advance(299)
        expect(maybe('language-window-loading')).toBeNull()
        await view.advance(1)
        const spinner = part('language-window-loading')
        expect(spinner.getAttribute('role')).toBe('status')
        expect(spinner.textContent?.trim()).toBe('Loading…')
        expect(ru.contains(spinner)).toBe(true)
        expect(
          document.querySelectorAll('[data-id="language-window-loading"]'),
        ).toHaveLength(1)

        await view.update(() => server.reply('success'))
        await view.settle()
        expect(body()).toBeNull()
        expect(document.activeElement).toBe(opener)
      })
    })

    it("W12 keeps the window open on a refusal, with the server's words in it and the toast, and the mark where it was", async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        await open(view)
        await click(view, part('language-window-suggestion-ru'))
        await view.update(() => server.reply('fail'))
        await view.settle()

        expect(body()).not.toBeNull()
        expect(part('hilos-action-error').textContent).toContain(
          LANGUAGE_CHOICE_REFUSAL,
        )
        expect(openDialog().contains(part('hilos-action-error'))).toBe(true)
        expect(hilosToasts.toasts.get()).toMatchObject([
          { message: LANGUAGE_CHOICE_REFUSAL, severity: 'error' },
        ])
        expect(
          part('language-window-language-en').getAttribute('aria-current'),
        ).toBe('true')
        expect(
          part('language-window-suggestion-ru').hasAttribute('aria-current'),
        ).toBe(false)
        expect(
          part('language-window-suggestion-ru').hasAttribute('aria-busy'),
        ).toBe(false)
        expect(locked(part('language-window-suggestion-ru'))).toBe(false)
        expect(part('language-window-close').disabled).toBe(false)

        // The next opening starts without the old refusal.
        await click(view, part('language-window-close'))
        expect(body()).toBeNull()
        await open(view)
        expect(maybe('hilos-action-error')).toBeNull()
      })
    })

    it('W13 sends a region of the full view, stays open on success, and moves the mark only with the handshake', async () => {
      await withLanguageWindow({ account: true }, async (view) => {
        const { server } = view
        await open(view)
        await click(view, part('language-window-full'))

        const ruRu = part('language-window-variant-ru_RU')
        await click(view, ruRu)
        expect(server.sendAction).toHaveBeenCalledExactlyOnceWith(
          'hilos_language_choice',
          { languageId: 2, localeId: 21 },
          '1',
        )
        expect(ruRu.getAttribute('aria-busy')).toBe('true')
        expect(locked(ruRu)).toBe(true)
        await view.advance(300)
        expect(ruRu.contains(part('language-window-loading'))).toBe(true)
        await view.update(() => server.reply('success'))
        await view.settle()
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')
        expect(ruRu.getAttribute('aria-pressed')).toBe('false')
        expect(ruRu.hasAttribute('aria-busy')).toBe(false)
        expect(maybe('language-window-loading')).toBeNull()

        await view.update(() =>
          server.handshake(
            {
              ...DEFAULT_TAB_LANGUAGE,
              languageId: 2,
              languageCode: 'ru',
              localeId: 21,
              localeCode: 'ru_RU',
            },
            1,
            { languageId: 2, localeId: 21 },
          ),
        )
        expect(
          part('language-window-variant-ru_RU').getAttribute('aria-pressed'),
        ).toBe('true')

        // "No region" is a variant too, and the window still stays.
        await click(view, part('language-window-variant-en'))
        expect(server.sendAction).toHaveBeenLastCalledWith(
          'hilos_language_choice',
          { languageId: 1, localeId: 10 },
          '2',
        )
        await view.update(() => server.reply('success'))
        await view.settle()
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')
        expect(
          part('language-window-variant-ru_RU').getAttribute('aria-pressed'),
        ).toBe('true')

        // A suggestion in the full view chooses too, and the window stays.
        await click(view, part('language-window-suggestion-en'))
        expect(server.sendAction).toHaveBeenLastCalledWith(
          'hilos_language_choice',
          { languageId: 1, localeId: 11 },
          '3',
        )
        await view.update(() => server.reply('success'))
        await view.settle()
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')
        expect(server.sendAction).toHaveBeenCalledTimes(3)
      })
    })

    it('W14 does not let a late success close a new opening', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        await open(view)
        await click(view, part('language-window-language-ru'))
        expect(server.sendAction).toHaveBeenCalledOnce()

        // Signing in closes the window under the write; then it opens again.
        await view.update(() => server.handshake(DEFAULT_TAB_LANGUAGE, 2))
        expect(body()).toBeNull()
        await open(view)
        expect(body()).not.toBeNull()
        expect(locked(part('language-window-language-ru'))).toBe(true)

        await view.update(() => server.reply('success', '1'))
        await view.settle()
        expect(body()).not.toBeNull()
        expect(hilosLanguageWindowView.get()).toBe('simple')
        expect(locked(part('language-window-language-ru'))).toBe(false)
      })
    })

    it('W15 closes the open window on sign-in, sign-out, the start and the end of impersonation, and leaving the page', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        const changes: (() => void)[] = [
          () => server.handshake(DEFAULT_TAB_LANGUAGE, 2),
          () => server.handshake(DEFAULT_TAB_LANGUAGE, null),
          () => server.handshake(DEFAULT_TAB_LANGUAGE, 1),
          () => server.handshake(DEFAULT_TAB_LANGUAGE, 2, undefined, 1),
          () => server.handshake(DEFAULT_TAB_LANGUAGE, 1),
          () => server.leave(),
        ]
        for (const change of changes) {
          await open(view)
          await click(view, part('language-window-full'))
          expect(body()).not.toBeNull()
          await view.update(change)
          expect(body()).toBeNull()
          expect(hilosLanguageWindowView.get()).toBeNull()
        }
        expect(server.sendAction).not.toHaveBeenCalled()
      })
    })

    it('W16 marks the window loading until it has a list, then ready through redraws, views, reconnects and a write', async () => {
      await withLanguageWindow({ languages: null }, async (view) => {
        const { server } = view
        expect(marker()).toBeNull()

        await open(view)
        expect(marker()).toBe('loading')
        expect(maybe('hilos-language-window-state')?.hidden).toBe(true)

        await view.update(() => server.languages(WINDOW_LANGUAGES))
        expect(marker()).toBe('ready')

        await view.update(() =>
          server.languages(
            WINDOW_LANGUAGES.filter((language) => language.code !== 'pt'),
          ),
        )
        expect(marker()).toBe('ready')
        await view.update(() => server.handshake(GERMAN_TAB_LANGUAGE))
        expect(marker()).toBe('ready')
        await view.update(() => server.browserLanguages(['de-CH']))
        expect(marker()).toBe('ready')
        await click(view, part('language-window-full'))
        expect(marker()).toBe('ready')
        await view.update(() => server.state('reconnecting'))
        expect(marker()).toBe('ready')
        await view.update(() => server.state('connected'))
        expect(marker()).toBe('ready')

        await click(view, part('language-window-variant-de'))
        expect(server.sendAction).toHaveBeenCalledOnce()
        expect(marker()).toBe('ready')
        await view.update(() => server.reply('success'))
        await view.settle()
        expect(marker()).toBe('ready')

        await click(view, part('language-window-close'))
        expect(marker()).toBeNull()
      })
    })

    it('W17 keeps focus on the dialog when the pressed row goes away under its write', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        await open(view)
        await click(view, part('language-window-full'))
        await click(view, part('language-window-variant-ru_UA'))
        expect(server.sendAction).toHaveBeenCalledOnce()

        await view.update(() =>
          server.languages(
            WINDOW_LANGUAGES.filter((language) => language.code !== 'ru'),
          ),
        )
        await view.settle()
        expect(maybe('language-window-variant-ru_UA')).toBeNull()
        expect(document.activeElement).toBe(dialog())

        await view.update(() => server.reply('fail'))
        await view.settle()
        expect(body()).not.toBeNull()
        expect(document.activeElement).toBe(dialog())
        expect(document.activeElement).not.toBe(document.body)
      })
    })

    it('W18 shows a refusal only in the opening that sent the choice', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        const russian = () => part('language-window-language-ru')

        await open(view)
        await click(view, russian())
        expect(server.sendAction).toHaveBeenCalledOnce()
        await view.update(closeLanguageWindow)
        expect(body()).toBeNull()
        await open(view)
        expect(locked(russian())).toBe(true)

        await view.update(() => server.reply('fail', '1'))
        await view.settle()
        expect(openDialog().getAttribute('aria-label')).toBe('Language')
        expect(locked(russian())).toBe(false)
        expect(maybe('hilos-action-error')).toBeNull()
        expect(hilosToasts.toasts.get()).toMatchObject([
          { message: LANGUAGE_CHOICE_REFUSAL, severity: 'error', repeats: 1 },
        ])

        await click(view, russian())
        expect(server.sendAction).toHaveBeenCalledTimes(2)
        await view.update(() => showLanguageWindowView('full'))
        await view.update(() => server.reply('fail'))
        await view.settle()
        const opened = openDialog()
        expect(opened.getAttribute('aria-label')).toBe('Language and region')
        expect(opened.contains(part('hilos-action-error'))).toBe(true)
        expect(part('hilos-action-error').textContent).toContain(
          LANGUAGE_CHOICE_REFUSAL,
        )
      })
    })

    it('W19 keeps a refusal out of the opening created during reply delivery', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        await open(view)
        await click(view, part('language-window-language-ru'))

        await view.update(() => {
          server.reply('fail', '1')
          void Promise.resolve().then(() => {
            closeLanguageWindow()
            openLanguageWindow()
          })
        })
        await view.settle()

        expect(openDialog().getAttribute('aria-label')).toBe('Language')
        expect(maybe('hilos-action-error')).toBeNull()
        expect(locked(part('language-window-language-ru'))).toBe(false)
        expect(hilosToasts.toasts.get()).toMatchObject([
          { message: LANGUAGE_CHOICE_REFUSAL, severity: 'error', repeats: 1 },
        ])
      })
    })

    it('W20 clears a visible refusal when the window reopens in one update', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        await open(view)
        await click(view, part('language-window-language-ru'))
        await view.update(() => server.reply('fail'))
        await view.settle()
        expect(part('hilos-action-error').textContent).toContain(
          LANGUAGE_CHOICE_REFUSAL,
        )

        await view.update(() => {
          closeLanguageWindow()
          openLanguageWindow()
        })

        expect(openDialog().getAttribute('aria-label')).toBe('Language')
        expect(maybe('hilos-action-error')).toBeNull()
        expect(server.sendAction).toHaveBeenCalledOnce()
      })
    })

    it('W21 keeps a remounted window open after the prior component succeeds', async () => {
      await withLanguageWindow({}, async (view) => {
        const { server } = view
        await open(view)
        await click(view, part('language-window-language-ru'))
        expect(server.sendAction).toHaveBeenCalledOnce()

        await view.remount()
        expect(hilosLanguageWindowView.get()).toBe('simple')
        expect(openDialog().getAttribute('aria-label')).toBe('Language')
        await view.update(() => server.reply('success', '1'))
        await view.settle()

        expect(hilosLanguageWindowView.get()).toBe('simple')
        expect(openDialog().getAttribute('aria-label')).toBe('Language')
        expect(locked(part('language-window-language-ru'))).toBe(false)
      })
    })
  })
}
