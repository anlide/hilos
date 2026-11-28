// Shared Language row cases on the real profile page. The view mounts outside.
import {
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  HILOS_PROFILE_ROOT_COPY,
  hilosLanguageWindowView,
  type HilosLanguageChoice,
} from '@hilos/core/base'

import {
  DEFAULT_AVAILABLE_LANGUAGES,
  DEFAULT_TAB_LANGUAGE,
} from './languageMenuFixtures.js'
import {
  languagesWithoutLocaleCountry,
  type ProfileLanguageRunner,
  type ProfileLanguageView,
  type WithProfileLanguage,
} from './profileLanguageFixtures.js'

function row(root: ParentNode): HTMLElement | null {
  return root.querySelector<HTMLElement>('[data-id="profile-language-row"]')
}

function valueOf(line: HTMLElement): HTMLElement {
  const value = line.querySelector<HTMLElement>('[data-id="profile-language"]')
  if (value === null) {
    throw new Error('Language value is missing')
  }

  return value
}

function shown(line: HTMLElement): string {
  return (valueOf(line).textContent ?? '').replace(/\s+/g, ' ').trim()
}

function nameOf(line: HTMLElement): HTMLElement {
  const name = valueOf(line).querySelector('span')
  if (name === null) {
    throw new Error('Language name is missing')
  }

  return name
}

function changeButton(line: HTMLElement): HTMLButtonElement {
  const button = line.querySelector<HTMLButtonElement>(
    '[data-id="profile-language-change"]',
  )
  if (button === null) {
    throw new Error('Language Change is missing')
  }

  return button
}

/** The choice of one catalog language, with a variant or with none. */
function choice(code: string, localeCode: string | null): HilosLanguageChoice {
  const language = DEFAULT_AVAILABLE_LANGUAGES.find(
    (item) => item.code === code,
  )
  if (language === undefined) {
    throw new Error(`Missing catalog language: ${code}`)
  }
  if (localeCode === null) {
    return { languageId: language.id, localeId: null }
  }
  const locale = language.locales.find((item) => item.code === localeCode)
  if (locale === undefined) {
    throw new Error(`Missing catalog locale: ${localeCode}`)
  }

  return { languageId: language.id, localeId: locale.id }
}

async function present(
  view: ProfileLanguageView,
  picked: HilosLanguageChoice | null,
): Promise<HTMLElement> {
  await view.update(() => {
    view.server.handshake(picked, DEFAULT_TAB_LANGUAGE)
    view.server.languages(DEFAULT_AVAILABLE_LANGUAGES)
  })
  const line = row(view.root)
  if (line === null) {
    throw new Error('Language row is missing')
  }

  return line
}

/** One text of steps and explicit results, with only lifecycle supplied locally. */
export function registerProfileLanguageCases(
  sdk: string,
  runner: ProfileLanguageRunner,
  withProfileLanguage: WithProfileLanguage,
): void {
  const { describe, it, expect } = runner

  describe(`Language row on ${sdk}`, () => {
    it('draws no Language row without a tab language and before the list', async () => {
      await withProfileLanguage(async (view) => {
        await view.update(() => view.server.handshake(null, null))

        expect(row(view.root)).toBeNull()
      })
    })

    it('shows the chosen language and the country of its variant', async () => {
      await withProfileLanguage(async (view) => {
        const line = await present(view, choice('en', 'en_GB'))

        expect(valueOf(line).previousElementSibling?.textContent?.trim()).toBe(
          HILOS_PROFILE_ROOT_COPY.language,
        )
        expect(shown(line)).toBe('English · United Kingdom')
        expect(nameOf(line).textContent).toBe('English')
        expect(nameOf(line).getAttribute('lang')).toBe('en')
        expect(line.querySelector('i')?.getAttribute('aria-hidden')).toBe(
          'true',
        )
        expect(changeButton(line).textContent?.trim()).toBe(
          HILOS_PROFILE_ROOT_COPY.change,
        )
      })
    })

    it('shows only the language when no variant was chosen', async () => {
      await withProfileLanguage(async (view) => {
        const line = await present(view, choice('ru', null))

        expect(shown(line)).toBe('Русский')
        expect(nameOf(line).getAttribute('lang')).toBe('ru')
        expect(nameOf(line).textContent).toBe('Русский')
      })
    })

    it('marks the tab language automatic when nothing was chosen', async () => {
      await withProfileLanguage(async (view) => {
        const line = await present(view, null)

        expect(shown(line)).toBe('English · automatic')
        expect(nameOf(line).textContent).toBe('English')
        expect(nameOf(line).getAttribute('lang')).toBe('en')
      })
    })

    it('opens the simple language window on Change and writes nothing', async () => {
      await withProfileLanguage(async (view) => {
        const line = await present(view, choice('en', 'en_GB'))

        await view.update(() => changeButton(line).click())

        expect(hilosLanguageWindowView.get()).toBe('simple')
        expect(view.server.sendAction).not.toHaveBeenCalled()
        expect(view.server.storageWrites).toEqual([])
        expect(
          view.root.querySelector('[data-id="language-window"]'),
        ).toBeNull()
      })
    })

    it('keeps Change closed under impersonation', async () => {
      await withProfileLanguage(async (view) => {
        const line = await present(view, choice('en', 'en_GB'))
        await view.update(() => view.server.impersonate())
        const button = changeButton(line)

        expect(button.disabled).toBe(true)
        expect(button.getAttribute('aria-describedby')).toBe(
          HILOS_IMPERSONATION_STRIP_TEXT_ID,
        )

        await view.update(() => button.click())

        expect(hilosLanguageWindowView.get()).toBeNull()
      })
    })

    it('redraws the same row from a new choice and a list without the variant country', async () => {
      await withProfileLanguage(async (view) => {
        const line = await present(view, choice('en', 'en_GB'))

        await view.update(() =>
          view.server.handshake(choice('ru', 'ru_RU'), DEFAULT_TAB_LANGUAGE),
        )

        expect(row(view.root)).toBe(line)
        expect(shown(line)).toBe('Русский · Russia')
        expect(nameOf(line).getAttribute('lang')).toBe('ru')

        await view.update(() =>
          view.server.languages(languagesWithoutLocaleCountry('ru_RU')),
        )

        expect(row(view.root)).toBe(line)
        expect(shown(line)).toBe('Русский')
        expect(nameOf(line).getAttribute('lang')).toBe('ru')
      })
    })
  })
}
