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
})
