import { expect, test as base } from '../test.js'
import {
  gotoPage,
  watchTabLanguages,
  type TabLanguageFrameLog,
} from '../../../../../framework/frontend/e2e/index.js'
import { switchLocaleOn } from '../../../../../framework/frontend/scripts/i18n.mjs'
import {
  i18nFixtures,
  type I18nFixtureScope,
} from '../../../../../framework/frontend/scripts/i18nFixtures.mjs'

const test = base.extend<{ i18n: I18nFixtureScope }>({ i18n: i18nFixtures })

// Drawn once with test:e2e-time-zone. The scenario does not depend on the zone.
test.use({ locale: 'ja', timezoneId: 'America/Coyhaique' })

test('a Japanese browser reads the country of the connection', async ({
  page,
  i18n,
}) => {
  await i18n.exampleInstallation()
  await i18n.ownLocale('uk-UA')
  await switchLocaleOn('uk-UA')
  await i18n.countryState('at', { enabled: true, defaultLocale: 'de-AT' })
  await i18n.countryState('ua', { enabled: true, defaultLocale: 'uk-UA' })
  const tabs = watchTabLanguages(page)
  let afterSocket = 0

  await test.step('from Austria a Japanese browser reads Deutsch', async () => {
    await i18n.connectionCountry('AT')
    await gotoPage(expect, page, '/')
    await expect
      .poll(() => languageOfNewSocket(tabs, afterSocket))
      .toEqual({ languageCode: 'de', localeCode: 'de-AT' })
    afterSocket = newestSocket(tabs)
    await expect(page.locator('html')).toHaveAttribute('lang', 'de')
  })

  await test.step('from Ukraine, whose language is off, it reads English', async () => {
    await i18n.connectionCountry('UA')
    await gotoPage(expect, page, '/')
    await expect
      .poll(() => languageOfNewSocket(tabs, afterSocket))
      .toEqual({ languageCode: 'en', localeCode: 'en' })
    await expect(page.locator('html')).toHaveAttribute('lang', 'en')
  })
})

function newestSocket(frames: readonly TabLanguageFrameLog[]): number {
  let newest = 0
  for (const frame of frames) {
    if (frame.socket > newest) newest = frame.socket
  }
  return newest
}

function languageOfNewSocket(
  frames: readonly TabLanguageFrameLog[],
  afterSocket: number,
): { languageCode: unknown; localeCode: unknown } | undefined {
  let chosen: TabLanguageFrameLog | undefined
  for (const frame of frames) {
    if (frame.socket <= afterSocket) continue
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
