import { expect, test as base } from '../test.js'
import {
  gotoPage,
  timeZoneContextOptions,
  watchTabLanguages,
  type TabLanguageFrameLog,
} from '../../../../../framework/frontend/e2e/index.js'
import { switchLocaleOn } from '../../../../../framework/frontend/scripts/i18n.mjs'
import {
  i18nFixtures,
  type I18nFixtureScope,
} from '../../../../../framework/frontend/scripts/i18nFixtures.mjs'

const test = base.extend<{ i18n: I18nFixtureScope }>({ i18n: i18nFixtures })

// Europe/Vienna (AT) is chosen deliberately for the connection-country check
// and stays distinct from the stand's UTC project zone.
test.use({ locale: 'ja', timezoneId: 'Europe/Vienna' })

test('the country of the connection applies only when the browser time zone matches', async ({
  browser,
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  await i18n.ownLocale('uk-UA')
  await switchLocaleOn('uk-UA')
  await i18n.countryState('at', { enabled: true, defaultLocale: 'de-AT' })
  await i18n.countryState('ua', { enabled: true, defaultLocale: 'uk-UA' })
  await i18n.countryState('gb', { enabled: true, defaultLocale: 'en-GB' })
  await i18n.countryState('us', { enabled: true, defaultLocale: 'en-US' })

  await test.step('from Austria with a matching Vienna time zone, a Japanese browser reads Deutsch', async () => {
    await i18n.connectionCountry('AT')
    const tabs = watchTabLanguages(page)
    await gotoPage(expect, page, '/')
    await expect
      .poll(() => latestTabLanguage(tabs))
      .toEqual({ languageCode: 'de', localeCode: 'de-AT' })
    await expect(page.locator('html')).toHaveAttribute('lang', 'de')
  })

  await test.step('from Ukraine with a matching Kyiv time zone, whose language is off, it reads English', async () => {
    await i18n.connectionCountry('UA')
    const context = await browser.newContext({
      ...timeZoneContextOptions(test.info().project.use, 'Europe/Kyiv'),
      locale: 'ja',
    })
    try {
      const stepPage = await context.newPage()
      const tabs = watchTabLanguages(stepPage)
      await gotoPage(expect, stepPage, '/')
      await expect
        .poll(() => latestTabLanguage(tabs))
        .toEqual({ languageCode: 'en', localeCode: 'en' })
      await expect(stepPage.locator('html')).toHaveAttribute('lang', 'en')
    } finally {
      await context.close()
    }
  })

  await test.step('from Austria with a Tokyo time zone, the mismatched country is skipped for language and region', async () => {
    await i18n.connectionCountry('AT')
    const context = await browser.newContext({
      ...timeZoneContextOptions(test.info().project.use, 'Asia/Tokyo'),
      locale: 'ja',
    })
    try {
      const stepPage = await context.newPage()
      const tabs = watchTabLanguages(stepPage)
      await gotoPage(expect, stepPage, '/')
      await expect
        .poll(() => latestTabLanguage(tabs))
        .toEqual({ languageCode: 'en', localeCode: 'en' })
      await expect(stepPage.locator('html')).toHaveAttribute('lang', 'en')
    } finally {
      await context.close()
    }
  })

  await test.step('from the United States with a London time zone, an en-GB browser keeps its own region', async () => {
    await i18n.connectionCountry('US')
    const context = await browser.newContext({
      ...timeZoneContextOptions(test.info().project.use, 'Europe/London'),
      locale: 'en-GB',
    })
    try {
      const stepPage = await context.newPage()
      const tabs = watchTabLanguages(stepPage)
      await gotoPage(expect, stepPage, '/')
      await expect
        .poll(() => latestTabLanguage(tabs))
        .toEqual({ languageCode: 'en', localeCode: 'en-GB' })
      await expect(stepPage.locator('html')).toHaveAttribute('lang', 'en')
    } finally {
      await context.close()
    }
  })
})

function latestTabLanguage(
  frames: readonly TabLanguageFrameLog[],
): { languageCode: unknown; localeCode: unknown } | undefined {
  let chosen: TabLanguageFrameLog | undefined
  for (const frame of frames) {
    if (chosen === undefined || frame.socket >= chosen.socket) chosen = frame
  }
  if (chosen === undefined) return undefined
  const language = chosen.tabLanguage
  if (language === null || typeof language !== 'object') return undefined
  if (!('languageCode' in language) || !('localeCode' in language)) {
    return undefined
  }
  return {
    languageCode: language.languageCode,
    localeCode: language.localeCode,
  }
}
