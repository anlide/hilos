import type {
  Expect,
  Fixtures,
  PlaywrightTestArgs,
  PlaywrightTestOptions,
  PlaywrightWorkerArgs,
  PlaywrightWorkerOptions,
  TestType,
} from '@playwright/test'

import { switchCountryOff, switchCountryOn } from '../scripts/i18n.mjs'
import {
  i18nFixtures,
  type I18nFixtureScope,
} from '../scripts/i18nFixtures.mjs'
import { emulateBrowserLanguages, expectLanguageWindowReady } from './i18n.js'
import { gotoPage, PAGE_READY } from './page.js'

interface GuestLanguageFixtures {
  i18n: I18nFixtureScope
}

type GuestLanguageCase = [
  title: string,
  body: (
    args: Pick<PlaywrightTestArgs, 'context' | 'page'> & GuestLanguageFixtures,
  ) => Promise<void>,
]

interface GuestLanguageCases {
  guest: GuestLanguageCase
}

/** Share the guest language journey with each demo's local runner and options. */
export function registerGuestLanguageScenarios<
  TestArgs extends PlaywrightTestArgs & PlaywrightTestOptions,
  WorkerArgs extends PlaywrightWorkerArgs & PlaywrightWorkerOptions,
>(
  test: TestType<TestArgs, WorkerArgs>,
  expect: Expect,
  register: (
    languageTest: TestType<TestArgs & GuestLanguageFixtures, WorkerArgs>,
    cases: GuestLanguageCases,
  ) => void,
): void {
  const fixtures: Fixtures<GuestLanguageFixtures, object, PlaywrightTestArgs> =
    {
      i18n: i18nFixtures,
    }
  const languageTest = test.extend<GuestLanguageFixtures>(fixtures)
  const cases: GuestLanguageCases = {
    guest: [
      "a guest's menu and language window are built from the tab's language, the live list and the browser, and a choice in the window or the menu switches the tab",
      async ({ context, page, i18n }) => {
        await i18n.exampleInstallation()
        await emulateBrowserLanguages(context, [
          'ru-UA',
          'uk',
          'en-US',
          'de-CH',
        ])

        await gotoPage(expect, page, '/', PAGE_READY)

        const navLanguage = page.getByTestId('nav-language')
        await expect(navLanguage).toHaveAccessibleName('Language: English')

        await navLanguage.click()

        const enOption = page.getByTestId('nav-language-option-en')
        await expect(enOption).toHaveCount(1)
        await expect(enOption).toHaveAttribute('aria-checked', 'true')

        const ruOption = page.getByTestId('nav-language-option-ru')
        await expect(ruOption).toHaveAccessibleName('Русский')

        const deOption = page.getByTestId('nav-language-option-de')
        await expect(deOption).toHaveAccessibleName('Deutsch')

        const ukOption = page.getByTestId('nav-language-option-uk')
        await expect(ukOption).toHaveCount(0)

        const allLanguages = page.getByTestId('nav-language-all')
        await expect(allLanguages).toBeVisible()

        await switchCountryOn('ua')
        i18n.defer(() => switchCountryOff('ua'))

        await expect(ruOption).toHaveAccessibleName('Русский, Ukraine')

        const anyWindow = page.getByRole('dialog')
        const fullWindow = page.getByRole('dialog', {
          name: 'Language and region',
          exact: true,
        })
        const simpleWindow = page.getByRole('dialog', {
          name: 'Language',
          exact: true,
        })

        await test.step('All languages… opens the window in its simple view', async () => {
          await allLanguages.click()
          await expectLanguageWindowReady(expect, page)
          await expect(simpleWindow).toBeVisible()

          const ruSuggestion = page.getByTestId('language-window-suggestion-ru')
          await expect(ruSuggestion).toContainText('Русский')
          await expect(ruSuggestion).toContainText('Ukraine')
          await expect(
            page.getByTestId('language-window-suggestion-en'),
          ).toContainText('English')
          await expect(
            page.getByTestId('language-window-suggestion-de'),
          ).toContainText('Deutsch')
          await expect(
            page.getByTestId('language-window-suggestion-uk'),
          ).toHaveCount(0)

          for (const code of ['de', 'pt', 'ru']) {
            await expect(
              page.getByTestId(`language-window-language-${code}`),
            ).toHaveCount(1)
          }
          const enLanguage = page.getByTestId('language-window-language-en')
          await expect(enLanguage).toHaveCount(1)
          await expect(enLanguage).toHaveAttribute('aria-current', 'true')
          await expect(
            page.getByTestId('language-window-language-uk'),
          ).toHaveCount(0)
        })

        await test.step('Language and region… turns the same window into the full view', async () => {
          await page.getByTestId('language-window-full').click()
          await expect(fullWindow).toBeVisible()
          await expect(anyWindow).toHaveCount(1)

          await expect(
            page.getByTestId('language-window-variant-ru'),
          ).toContainText('No region')
          await expect(
            page.getByTestId('language-window-variant-ru-UA'),
          ).toContainText('Ukraine')
          for (const code of ['ru-RU', 'ru-BY', 'ru-KZ']) {
            await expect(
              page.getByTestId(`language-window-variant-${code}`),
            ).toHaveCount(0)
          }
          await expect(
            anyWindow.getByRole('button', { pressed: true }),
          ).toHaveCount(0)
          await expect(
            page.getByTestId('language-window-row-en'),
          ).toContainText('selected, default region')

          const ruUa = fullWindow.getByTestId('language-window-variant-ru-UA')
          await ruUa.click()
          // The mark moves by the server's frame, and the window stays open.
          await expect(ruUa).toHaveAttribute('aria-pressed', 'true')
          await expect(fullWindow).toBeVisible()
          await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
        })

        await test.step('A language chosen in the simple view switches the tab and closes the window', async () => {
          await fullWindow.getByTestId('language-window-simple').click()
          await expect(simpleWindow).toBeVisible()

          await page.getByTestId('language-window-language-de').click()
          await expect(anyWindow).toHaveCount(0)
          await expect(page.locator('html')).toHaveAttribute('lang', 'de')
          await expect(navLanguage).toHaveAccessibleName('Language: Deutsch')

          await navLanguage.click()
          await allLanguages.click()
          await expectLanguageWindowReady(expect, page)
          await expect(
            page.getByTestId('language-window-language-de'),
          ).toHaveAttribute('aria-current', 'true')
        })

        await test.step('A suggestion chosen in the header menu switches the language', async () => {
          await page.keyboard.press('Escape')
          await expect(anyWindow).toHaveCount(0)
          await navLanguage.click()
          await ruOption.click()
          await expect(navLanguage).toBeEnabled()
          await expect(navLanguage).not.toHaveAttribute('aria-busy')
          await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
          await expect(navLanguage).toHaveAccessibleName('Language: Русский')
        })
      },
    ],
  }

  register(languageTest, cases)
}
