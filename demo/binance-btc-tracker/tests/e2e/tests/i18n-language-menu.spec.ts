import { expect, test as base } from '../test.js'
import {
  emulateBrowserLanguages,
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

test.use({ timezoneId: 'America/North_Dakota/Beulah' })

test('the header language menu reflects browser languages and updates live on country changes', async ({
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
  })

  await test.step('Simpler goes back and closing forgets the view', async () => {
    await page.getByTestId('language-window-simple').click()
    await expect(simpleWindow).toBeVisible()

    await page.keyboard.press('Escape')
    await expect(anyWindow).toHaveCount(0)
    await expect(navLanguage).toBeFocused()

    await navLanguage.click()
    await allLanguages.click()
    await expect(simpleWindow).toBeVisible()
  })
})
