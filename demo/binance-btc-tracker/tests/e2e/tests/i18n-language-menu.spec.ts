import type { BrowserContext } from '@playwright/test'
import { expect, test as base } from '../test.js'
import {
  bindTestUser,
  createTestUser,
  emulateBrowserLanguages,
  expectDocumentUnchanged,
  expectLanguageWindowReady,
  expectPageReady,
  expectSessionRotation,
  gotoPage,
  gotoPublicStatus,
  login,
  logout,
  markDocument,
  openSignIn,
  PAGE_READY,
  PASSWORD,
  signUp,
  timeZoneContextOptions,
  uniqueEmail,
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
import { seedTestUser } from '../../../../../framework/frontend/scripts/testUser.mjs'

const test = base.extend<{ i18n: I18nFixtureScope }>({ i18n: i18nFixtures })

// The browser asks for bare English. A browser naming a region of its own
// would take that variant on the region ladder as soon as a test switches its
// country on, before anybody chose it.
test.use({ timezoneId: 'America/North_Dakota/Beulah', locale: 'en' })

/**
 * One of the stand's hosts: its compose names a language's host by putting the
 * language's code before the main host, with the scheme and port kept.
 *
 * @param baseURL The stand's main address.
 * @param code The language whose host to name, null for the main one.
 * @returns The host's origin, without a trailing slash.
 */
function standOrigin(baseURL: string | undefined, code: string | null): string {
  if (baseURL === undefined) {
    throw new Error('the stand names no base address')
  }
  const url = new URL(baseURL)
  if (code !== null) {
    url.hostname = `${code}.${url.hostname}`
  }

  return url.origin
}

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

test('a right-to-left language turns the document right to left and back', async ({
  page,
  i18n,
}) => {
  await i18n.language({
    code: 'ar',
    nativeName: 'العربية',
    rtl: true,
    enabled: true,
  })
  await gotoPage(expect, page, '/', PAGE_READY)
  await markDocument(page)

  const navLanguage = page.getByTestId('nav-language')
  const allLanguages = page.getByTestId('nav-language-all')
  const dialog = page.getByRole('dialog')
  const html = page.locator('html')

  await test.step('Choosing Arabic sets the document to right-to-left', async () => {
    await navLanguage.click()
    await allLanguages.click()
    await expectLanguageWindowReady(expect, page)
    await page.getByTestId('language-window-language-ar').click()
    await expect(dialog).toHaveCount(0)
    await expect(html).toHaveAttribute('lang', 'ar')
    await expect(html).toHaveAttribute('dir', 'rtl')
    await expectDocumentUnchanged(expect, page)
  })

  await test.step('Choosing English sets the document back to left-to-right', async () => {
    await navLanguage.click()
    await allLanguages.click()
    await expectLanguageWindowReady(expect, page)
    await page.getByTestId('language-window-language-en').click()
    await expect(dialog).toHaveCount(0)
    await expect(html).toHaveAttribute('lang', 'en')
    await expect(html).toHaveAttribute('dir', 'ltr')
    await expectDocumentUnchanged(expect, page)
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

test('on a language address another language is a move: with its own address nothing is remembered, without one the account keeps it first', async ({
  baseURL,
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  const main = standOrigin(baseURL, null)
  const german = standOrigin(baseURL, 'de')
  const russian = standOrigin(baseURL, 'ru')
  // Every host keeps a session of its own: the person signs in on both.
  const person = await createTestUser(expect, page)
  await bindTestUser(expect, page, person, { origin: german })
  const html = page.locator('html')
  const navLanguage = page.getByTestId('nav-language')

  await test.step('a language address sets its language for a signed-in person', async () => {
    await gotoPublicStatus(expect, page, `${german}/status`)
    await expect(navLanguage).toHaveAccessibleName('Language: Deutsch')
    await expect(html).toHaveAttribute('lang', 'de')
  })

  await test.step('choosing a language with its own address goes there and leaves the account alone', async () => {
    await navLanguage.click()
    await page.getByTestId('nav-language-all').click()
    await expectLanguageWindowReady(expect, page)
    await page.getByTestId('language-window-language-ru').click()
    await page.waitForURL(`${russian}/status`)
    await expect(html).toHaveAttribute('lang', 'ru')

    await gotoPublicStatus(expect, page, `${main}/status`)
    // The menu draws only once the server named the tab's language.
    await expect(navLanguage).toHaveAccessibleName('Language: English')
    await expect(html).toHaveAttribute('lang', 'en')
  })

  await test.step('choosing a language without an address goes to the main address and the account keeps it', async () => {
    await gotoPublicStatus(expect, page, `${german}/status`)
    await navLanguage.click()
    await page.getByTestId('nav-language-all').click()
    await expectLanguageWindowReady(expect, page)
    await page.getByTestId('language-window-language-pt').click()
    await page.waitForURL(`${main}/status`)
    await expect(html).toHaveAttribute('lang', 'pt')
    await expect(navLanguage).toHaveAccessibleName('Language: Português')

    await gotoPublicStatus(expect, page, `${german}/status`)
    await expect(html).toHaveAttribute('lang', 'de')
  })
})

test("sign-in brings the account's language over the guest's choice, and sign-out keeps it", async ({
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  const person = await seedTestUser({
    email: uniqueEmail(),
    languageCode: 'de',
  })
  const navLanguage = page.getByTestId('nav-language')
  const html = page.locator('html')

  await test.step('a guest chooses Russian', async () => {
    await gotoPage(expect, page, '/')
    await navLanguage.click()
    await page.getByTestId('nav-language-all').click()
    await expectLanguageWindowReady(expect, page)
    await page.getByTestId('language-window-language-ru').click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(html).toHaveAttribute('lang', 'ru')
  })

  await test.step("sign-in switches the screen to the account's language without a reload", async () => {
    await markDocument(page)
    await openSignIn(expect, page)
    await login(expect, page, person.email, PASSWORD)
    await expect(html).toHaveAttribute('lang', 'de')
    await expect(navLanguage).toHaveAccessibleName('Language: Deutsch')
    await expectDocumentUnchanged(expect, page)
  })

  await test.step('sign-out keeps the language, and the browser remembers it as its own', async () => {
    // Sign-out rotates the session token. A reload before the exchange would
    // bring the old cookie and open a fresh anonymous session.
    await expectSessionRotation(expect, page, () => logout(expect, page))
    await expect(html).toHaveAttribute('lang', 'de')
    await expect(navLanguage).toHaveAccessibleName('Language: Deutsch')

    await page.reload()
    await expectPageReady(expect, page)
    await expect(html).toHaveAttribute('lang', 'de')
    await navLanguage.click()
    await page.getByTestId('nav-language-all').click()
    await expectLanguageWindowReady(expect, page)
    await expect(
      page.getByTestId('language-window-language-de'),
    ).toHaveAttribute('aria-current', 'true')
  })
})

test('registration records the language on screen with the region the guest chose', async ({
  browser,
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  await switchCountryOn('at')
  i18n.defer(() => switchCountryOff('at'))
  const contexts: BrowserContext[] = []
  try {
    const person =
      await test.step('a guest chooses German of Austria and registers', async () => {
        await gotoPage(expect, page, '/')
        await page.getByTestId('nav-language').click()
        await page.getByTestId('nav-language-all').click()
        await expectLanguageWindowReady(expect, page)
        await page.getByTestId('language-window-full').click()
        const deAt = page.getByTestId('language-window-variant-de-AT')
        await deAt.click()
        await expect(deAt).not.toHaveAttribute('aria-busy')
        await expect(deAt).toHaveAttribute('aria-pressed', 'true')
        await page.keyboard.press('Escape')
        await expect(page.getByRole('dialog')).toHaveCount(0)

        const registered = await signUp(expect, page)
        await expect(page.locator('html')).toHaveAttribute('lang', 'de')

        return registered
      })

    await test.step('another browser signs in and finds the language and the region in the account', async () => {
      const secondContext = await browser.newContext({
        ...timeZoneContextOptions(
          test.info().project.use,
          'America/North_Dakota/Beulah',
        ),
        locale: 'en',
      })
      contexts.push(secondContext)
      const second = await secondContext.newPage()
      await gotoPage(expect, second, '/')
      await openSignIn(expect, second)
      await login(expect, second, person.email)
      await expect(second.locator('html')).toHaveAttribute('lang', 'de')

      await second.getByTestId('nav-language').click()
      await second.getByTestId('nav-language-all').click()
      await expectLanguageWindowReady(expect, second)
      await second.getByTestId('language-window-full').click()
      await expect(
        second.getByTestId('language-window-variant-de-AT'),
      ).toHaveAttribute('aria-pressed', 'true')
    })
  } finally {
    await Promise.all(contexts.map((opened) => opened.close()))
  }
})
