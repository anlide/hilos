import { expect, test as base } from '../test.js'
import {
  createTestUser,
  emulateBrowserLanguages,
  expectLanguageWindowReady,
  gotoPage,
  PAGE_READY,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  switchCountryOff,
  switchCountryOn,
} from '../../../../../framework/frontend/scripts/i18n.mjs'
import {
  i18nFixtures,
  type I18nFixtureScope,
} from '../../../../../framework/frontend/scripts/i18nFixtures.mjs'

const test = base.extend<{ i18n: I18nFixtureScope }>({ i18n: i18nFixtures })

test("a guest's menu and language window are built from the tab's language, the live list and the browser, and a choice in the window switches the tab", async ({
  context,
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  await emulateBrowserLanguages(context, ['ru-UA', 'uk', 'en-US', 'de-CH'])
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
    await expect(page.getByTestId('language-window-suggestion-uk')).toHaveCount(
      0,
    )

    for (const code of ['de', 'pt', 'ru']) {
      await expect(
        page.getByTestId(`language-window-language-${code}`),
      ).toHaveCount(1)
    }
    const enLanguage = page.getByTestId('language-window-language-en')
    await expect(enLanguage).toHaveCount(1)
    await expect(enLanguage).toHaveAttribute('aria-current', 'true')
    await expect(page.getByTestId('language-window-language-uk')).toHaveCount(0)
  })

  await test.step('Language and region… turns the same window into the full view', async () => {
    await page.getByTestId('language-window-full').click()
    await expect(
      page.getByRole('dialog', { name: 'Language and region', exact: true }),
    ).toBeVisible()
    await expect(anyWindow).toHaveCount(1)

    await expect(page.getByTestId('language-window-variant-ru')).toContainText(
      'No region',
    )
    await expect(
      page.getByTestId('language-window-variant-ru-UA'),
    ).toContainText('Ukraine')
    for (const code of ['ru-RU', 'ru-BY', 'ru-KZ']) {
      await expect(
        page.getByTestId(`language-window-variant-${code}`),
      ).toHaveCount(0)
    }
    await expect(anyWindow.getByRole('button', { pressed: true })).toHaveCount(
      0,
    )
    await expect(page.getByTestId('language-window-row-en')).toContainText(
      'selected, default region',
    )

    const ruUa = page.getByTestId('language-window-variant-ru-UA')
    await ruUa.click()
    // The mark moves by the server's frame, and the window stays open.
    await expect(ruUa).toHaveAttribute('aria-pressed', 'true')
    await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
  })

  await test.step('A language chosen in the simple view switches the tab and closes the window', async () => {
    await page.getByTestId('language-window-simple').click()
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
})

test("a signed-in person's profile shows the account's language and region, and Change opens the language window", async ({
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  await switchCountryOn('gb')
  i18n.defer(() => switchCountryOff('gb'))
  await createTestUser(expect, page, {
    languageCode: 'en',
    localeCode: 'en-GB',
  })
  await gotoPage(expect, page, '/profile', PAGE_READY)

  const simpleWindow = page.getByRole('dialog', {
    name: 'Language',
    exact: true,
  })
  const anyWindow = page.getByRole('dialog')

  await test.step("The Language row shows the account's language and region", async () => {
    await expect(page.getByTestId('profile-language')).toHaveText(
      'English · United Kingdom',
    )
  })

  await test.step('Change opens the language window in its simple view', async () => {
    await page.getByTestId('profile-language-change').click()
    await expect(simpleWindow).toBeVisible()
    await expectLanguageWindowReady(expect, page)
    await expect(
      page.getByTestId('language-window-language-en'),
    ).toHaveAttribute('aria-current', 'true')
  })

  await test.step('Closing returns focus to Change', async () => {
    await page.keyboard.press('Escape')
    await expect(anyWindow).toHaveCount(0)
    await expect(page.getByTestId('profile-language-change')).toBeFocused()
  })
})
