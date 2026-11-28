import type { BrowserContext } from '@playwright/test'
import { expect, test as base } from '../test.js'
import {
  bindTestUser,
  createTestUser,
  emulateBrowserLanguages,
  expectDocumentUnchanged,
  expectLanguageWindowReady,
  expectPageReady,
  gotoPage,
  gotoPublicStatus,
  markDocument,
  PAGE_READY,
  timeZoneContextOptions,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  switchCountryOff,
  switchCountryOn,
} from '../../../../../framework/frontend/scripts/i18n.mjs'
import { beatStatusHeartbeat } from '../../../../../framework/frontend/scripts/statusMoments.mjs'
import {
  i18nFixtures,
  type I18nFixtureScope,
} from '../../../../../framework/frontend/scripts/i18nFixtures.mjs'

const test = base.extend<{ i18n: I18nFixtureScope }>({ i18n: i18nFixtures })

// The browser asks for bare English. A browser naming a region of its own
// would take that variant on the region ladder as soon as a test switches its
// country on, before anybody chose it.
test.use({ timezoneId: 'America/North_Dakota/Beulah', locale: 'en' })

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
  })

  await test.step('Simpler goes back and closing forgets the view', async () => {
    await page.getByTestId('language-window-simple').click()
    await expect(simpleWindow).toBeVisible()

    await page.keyboard.press('Escape')
    await expect(anyWindow).toHaveCount(0)
    await expect(navLanguage).toBeFocused()

    await navLanguage.click()
    await allLanguages.click()
    await expectLanguageWindowReady(expect, page)
    await expect(simpleWindow).toBeVisible()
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

test("a guest's choice moves this browser's tabs at once and survives a reload and a new tab", async ({
  context,
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  await switchCountryOn('us')
  i18n.defer(() => switchCountryOff('us'))
  await beatStatusHeartbeat()

  await gotoPublicStatus(expect, page)
  const second = await context.newPage()
  await gotoPublicStatus(expect, second)
  await markDocument(second)
  const lastUpdate = second.getByTestId('public-status-last-update')

  await test.step('a variant chosen in the full view reformats the other tab without a reload', async () => {
    await expect(lastUpdate).toHaveText(
      /Last update from the system: \d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}/,
    )

    await page.getByTestId('nav-language').click()
    await page.getByTestId('nav-language-all').click()
    await expectLanguageWindowReady(expect, page)
    await page.getByTestId('language-window-full').click()
    const enUs = page.getByTestId('language-window-variant-en-US')
    await enUs.click()
    await expect(enUs).not.toHaveAttribute('aria-busy')
    // The mark moves by the server's frame, and the window stays open.
    await expect(enUs).toHaveAttribute('aria-pressed', 'true')

    await expect(lastUpdate).toHaveText(
      /Last update from the system: \d{2}\/\d{2}\/\d{4} \d{2}:\d{2}:\d{2} (AM|PM)/,
    )
    await expect(second.locator('html')).toHaveAttribute('lang', 'en')
    await expectDocumentUnchanged(expect, second)
  })

  await test.step('a language chosen in the simple view switches both tabs and closes the window', async () => {
    await page.getByTestId('language-window-simple').click()
    await page.getByTestId('language-window-language-ru').click()
    await expect(page.getByRole('dialog')).toHaveCount(0)

    for (const tab of [page, second]) {
      await expect(tab.locator('html')).toHaveAttribute('lang', 'ru')
      await expect(tab.getByTestId('nav-language')).toHaveAccessibleName(
        'Language: Русский',
      )
    }
  })

  await test.step('a reload and a new tab of this browser keep the choice', async () => {
    await second.reload()
    await expectPageReady(expect, second)
    await expect(second.locator('html')).toHaveAttribute('lang', 'ru')

    const third = await context.newPage()
    await gotoPage(expect, third, '/')
    await expect(third.locator('html')).toHaveAttribute('lang', 'ru')
    await third.getByTestId('nav-language').click()
    await third.getByTestId('nav-language-all').click()
    await expectLanguageWindowReady(expect, third)
    await expect(
      third.getByTestId('language-window-language-ru'),
    ).toHaveAttribute('aria-current', 'true')
  })
})

test("a signed-in person's choice reaches their other session and not a stranger's", async ({
  browser,
  context,
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  await emulateBrowserLanguages(context, ['de'])
  const contexts: BrowserContext[] = []
  try {
    const person = await createTestUser(expect, page)
    const options = {
      ...timeZoneContextOptions(
        test.info().project.use,
        'America/North_Dakota/Beulah',
      ),
      locale: 'en',
    }
    const secondContext = await browser.newContext(options)
    contexts.push(secondContext)
    const second = await secondContext.newPage()
    await bindTestUser(expect, second, person)
    const strangerContext = await browser.newContext(options)
    contexts.push(strangerContext)
    const stranger = await strangerContext.newPage()
    await createTestUser(expect, stranger)

    await test.step("a suggestion chosen in the header menu switches the person's other session", async () => {
      const navLanguage = page.getByTestId('nav-language')
      await navLanguage.click()
      await page.getByTestId('nav-language-option-de').click()
      await expect(navLanguage).not.toHaveAttribute('aria-busy')
      await expect(navLanguage).toBeEnabled()

      for (const tab of [page, second]) {
        await expect(tab.locator('html')).toHaveAttribute('lang', 'de')
        await expect(tab.getByTestId('nav-language')).toHaveAccessibleName(
          'Language: Deutsch',
        )
      }
      await expect(stranger.locator('html')).toHaveAttribute('lang', 'en')
      await expect(stranger.getByTestId('nav-language')).toHaveAccessibleName(
        'Language: English',
      )
    })

    await test.step("the other session keeps the account's choice on reload and its window marks it", async () => {
      await second.reload()
      await expectPageReady(expect, second)
      await expect(second.locator('html')).toHaveAttribute('lang', 'de')
      await second.getByTestId('nav-language').click()
      await second.getByTestId('nav-language-all').click()
      await expectLanguageWindowReady(expect, second)
      await expect(
        second.getByTestId('language-window-language-de'),
      ).toHaveAttribute('aria-current', 'true')
    })
  } finally {
    await Promise.all(contexts.map((opened) => opened.close()))
  }
})
