import { expect, test as base } from '../test.js'
import {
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

test('a guest picks a language and a variant in the Angular header menu and window', async ({
  context,
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  await switchCountryOn('ua')
  i18n.defer(() => switchCountryOff('ua'))
  await emulateBrowserLanguages(context, ['ru-UA', 'uk', 'en-US', 'de-CH'])
  await gotoPage(expect, page, '/', PAGE_READY)

  const navLanguage = page.getByTestId('nav-language')
  const russianOption = page.getByTestId('nav-language-option-ru')
  const allLanguages = page.getByTestId('nav-language-all')
  const dialogs = page.getByRole('dialog')
  const simpleWindow = page.getByRole('dialog', {
    name: 'Language',
    exact: true,
  })
  const fullWindow = page.getByRole('dialog', {
    name: 'Language and region',
    exact: true,
  })
  const document = page.locator('html')

  await test.step('the header menu is built from the tab language, the live list and the browser', async () => {
    await expect(navLanguage).toHaveAccessibleName('Language: English')
    await navLanguage.click()

    const englishOption = page.getByTestId('nav-language-option-en')
    await expect(englishOption).toHaveCount(1)
    await expect(englishOption).toHaveAttribute('aria-checked', 'true')
    await expect(russianOption).toHaveAccessibleName('Русский, Ukraine')
    await expect(
      page.getByTestId('nav-language-option-de'),
    ).toHaveAccessibleName('Deutsch')
    await expect(page.getByTestId('nav-language-option-uk')).toHaveCount(0)
    await expect(allLanguages).toBeVisible()
  })

  await test.step('All languages… opens the shell window and Language and region… turns it into the full view', async () => {
    await allLanguages.click()
    await expect(simpleWindow).toBeVisible()
    await expectLanguageWindowReady(expect, page)
    await expect(
      simpleWindow.getByTestId('language-window-language-en'),
    ).toHaveAttribute('aria-current', 'true')

    await simpleWindow.getByTestId('language-window-full').click()
    await expect(fullWindow).toBeVisible()
    await expect(dialogs).toHaveCount(1)
  })

  await test.step('a variant chosen in the full view keeps the window open', async () => {
    const russianUkraine = fullWindow.getByTestId(
      'language-window-variant-ru-UA',
    )
    await russianUkraine.click()
    await expect(russianUkraine).toHaveAttribute('aria-pressed', 'true')
    await expect(fullWindow).toBeVisible()
    await expect(document).toHaveAttribute('lang', 'ru')
  })

  await test.step('a language chosen in the simple view closes the window', async () => {
    await fullWindow.getByTestId('language-window-simple').click()
    await simpleWindow.getByTestId('language-window-language-de').click()
    await expect(dialogs).toHaveCount(0)
    await expect(document).toHaveAttribute('lang', 'de')
    await expect(navLanguage).toHaveAccessibleName('Language: Deutsch')
  })

  await test.step('a suggestion chosen in the header menu switches the language', async () => {
    await navLanguage.click()
    await russianOption.click()
    await expect(navLanguage).toBeEnabled()
    await expect(navLanguage).not.toHaveAttribute('aria-busy')
    await expect(document).toHaveAttribute('lang', 'ru')
    await expect(navLanguage).toHaveAccessibleName('Language: Русский')
  })
})
