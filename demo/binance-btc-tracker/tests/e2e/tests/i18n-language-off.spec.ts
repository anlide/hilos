import { expect, test as base } from '../test.js'
import {
  clickSubmit,
  createTestUser,
  expectDocumentUnchanged,
  gotoPage,
  grantAdminToSelf,
  markDocument,
  PAGE_READY,
  timeZoneContextOptions,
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

// The administrator's page and the person's own browser share one zone.
const BROWSER_TIME_ZONE = 'Asia/Aqtobe'

test.use({ timezoneId: BROWSER_TIME_ZONE })

test("a language switched off and on moves a person's open tab away and back without a reload", async ({
  browser,
  page,
  i18n,
}) => {
  const { languages } = await i18n.exampleInstallation()
  // The person's region ru-UA can be chosen only while its country is on.
  await switchCountryOn('ua')
  i18n.defer(() => switchCountryOff('ua'))
  await grantAdminToSelf(expect, page)
  const personContext = await browser.newContext(
    timeZoneContextOptions(test.info().project.use, BROWSER_TIME_ZONE),
  )
  i18n.defer(() => personContext.close())
  const personPage = await personContext.newPage()
  const personDocument = personPage.locator('html')

  await test.step('the person who chose Russian reads the main page in it', async () => {
    await createTestUser(expect, personPage, {
      languageCode: 'ru',
      localeCode: 'ru-UA',
    })
    await gotoPage(expect, personPage, '/', PAGE_READY)
    await expect(personDocument).toHaveAttribute('lang', 'ru')
    await markDocument(personPage)
  })

  await gotoPage(
    expect,
    page,
    `/hilos/i18n/language/${languages.ru.id}`,
    PAGE_READY,
  )

  await test.step("switching Russian off moves the person's open tab to English", async () => {
    await clickSubmit(expect, page.getByTestId('language-card-switch-off'))
    await clickSubmit(
      expect,
      page.getByTestId('language-card-switch-off-confirm'),
    )
    await expect(
      page.getByTestId('language-card-switch-off-confirm'),
    ).toHaveCount(0)
    await expect(page.getByTestId('hilos-toast-success')).toContainText(
      'Language Русский (ru) switched off. Tabs moved to English: 1',
    )

    await expect(personDocument).toHaveAttribute('lang', 'en')
    await expectDocumentUnchanged(expect, personPage)
  })

  await test.step('switching Russian on brings the same tab back to it', async () => {
    await clickSubmit(expect, page.getByTestId('language-card-switch-on'))
    await clickSubmit(
      expect,
      page.getByTestId('language-card-switch-on-confirm'),
    )
    await expect(
      page.getByTestId('language-card-switch-on-confirm'),
    ).toHaveCount(0)

    await expect(personDocument).toHaveAttribute('lang', 'ru')
    await expectDocumentUnchanged(expect, personPage)
  })
})
