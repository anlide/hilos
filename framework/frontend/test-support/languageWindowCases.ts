// Shared LanguageWindow test cases across view layers.
import { hilosLanguageWindowView, openLanguageWindow } from '@hilos/core/base'

import {
  byId,
  DEFAULT_TAB_LANGUAGE,
  GERMAN_TAB_LANGUAGE,
  key,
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

    it('W03 marks the one suggestion that is exactly the mark', async () => {
      await withLanguageWindow(
        { tabLanguage: GERMAN_TAB_LANGUAGE },
        async (view) => {
          await open(view)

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

    it('W07 closes on a press in the simple view, stays open in the full one, and writes nowhere', async () => {
      await withLanguageWindow({}, async (view) => {
        const cookie = document.cookie

        await open(view)
        await click(view, part('language-window-language-ru'))
        expect(body()).toBeNull()

        await open(view)
        await click(view, part('language-window-suggestion-ru'))
        expect(body()).toBeNull()

        await open(view)
        await click(view, part('language-window-full'))
        await click(view, part('language-window-variant-ru_UA'))
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')
        await click(view, part('language-window-suggestion-ru'))
        expect(dialog()?.getAttribute('aria-label')).toBe('Language and region')

        expect(view.server.sendAction).not.toHaveBeenCalled()
        expect(view.server.storageWrites).toEqual([])
        expect(document.cookie).toBe(cookie)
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
  })
}
