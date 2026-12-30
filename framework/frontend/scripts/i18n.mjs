import { createStandCommandChannel } from './standCommand.mjs'

// The caller's wait: a hand-kept copy of CommandChannelWindows::CALLER_WAIT_SECONDS.
const REPLY_TIMEOUT_MS = 15_000
const sendCommand = createStandCommandChannel({ timeoutMs: REPLY_TIMEOUT_MS })

/**
 * @typedef {object} CreatedI18nFixture
 * @property {number} id Committed row id.
 * @property {string} code Address assigned by the library.
 * @property {boolean} enabled Committed switch value.
 */

/**
 * @typedef {object} I18nExampleInstallation
 * @property {ReadonlyArray<{code: string, nativeName: string, rtl?: boolean, enabled: boolean}>} languages
 *   Languages to create.
 * @property {ReadonlyArray<{code: string, own: boolean, currencySymbol: string, currencyCode: string, enabled: boolean}>} countries
 *   Countries, of which the command creates the own ones.
 * @property {ReadonlyArray<{code: string, enabled: boolean, manual?: boolean, reserved?: boolean}>} locales
 *   Locales: a manual one is created, any other is switched on when enabled,
 *   and a reserved one is cleared first.
 */

/**
 * @typedef {object} InstalledI18nExample
 * @property {Record<string, CreatedI18nFixture>} languages Created languages by code.
 * @property {Record<string, CreatedI18nFixture>} countries Created own countries by code.
 * @property {string[]} locales Codes of the locales created or switched on.
 */

/**
 * @typedef {object} I18nExampleCodes
 * @property {string[]} languages Language codes of the installation.
 * @property {string[]} countries Country codes of the installation.
 * @property {string[]} locales Locale codes of the installation.
 */

/**
 * Create a language precondition without replacing an existing row.
 *
 * @param {object} options
 * @param {string} options.code Reserved language code.
 * @param {string} options.nativeName Native language name.
 * @param {boolean} [options.rtl=false] Whether text reads right to left.
 * @param {boolean} [options.enabled=false] Initial switch value.
 * @returns {Promise<CreatedI18nFixture>}
 */
export async function createLanguage({
  code,
  nativeName,
  rtl = false,
  enabled = false,
}) {
  return /** @type {Promise<CreatedI18nFixture>} */ (
    sendCommand('test:i18n:language:create', { code, nativeName, rtl, enabled })
  )
}

/**
 * Create a country precondition without replacing an existing row.
 *
 * @param {object} options
 * @param {string} options.code Reserved country code.
 * @param {string} options.currencySymbol Currency symbol.
 * @param {string} options.currencyCode Currency code.
 * @param {boolean} [options.enabled=false] Initial switch value.
 * @returns {Promise<CreatedI18nFixture>}
 */
export async function createCountry({
  code,
  currencySymbol,
  currencyCode,
  enabled = false,
}) {
  return /** @type {Promise<CreatedI18nFixture>} */ (
    sendCommand('test:i18n:country:create', {
      code,
      currencySymbol,
      currencyCode,
      enabled,
    })
  )
}

/**
 * Create a locale precondition using formats chosen by the library.
 *
 * @param {object} options
 * @param {number} options.languageId Language row id.
 * @param {number | null} [options.countryId=null] Country row id, or countryless.
 * @param {boolean} [options.enabled=false] Initial switch value.
 * @returns {Promise<CreatedI18nFixture>}
 */
export async function createLocale({
  languageId,
  countryId = null,
  enabled = false,
}) {
  return /** @type {Promise<CreatedI18nFixture>} */ (
    sendCommand('test:i18n:locale:create', { languageId, countryId, enabled })
  )
}

/**
 * Clear an owned language and its dependencies; an absent row is already clean.
 *
 * @param {string} code Owned language code.
 * @returns {Promise<{code: string}>}
 */
export async function clearLanguage(code) {
  return /** @type {Promise<{code: string}>} */ (
    sendCommand('test:i18n:language:clear', { code })
  )
}

/**
 * Clear an owned country through its owner, preserving built-in guards.
 *
 * @param {string} code Owned country code.
 * @returns {Promise<{code: string}>}
 */
export async function clearCountry(code) {
  return /** @type {Promise<{code: string}>} */ (
    sendCommand('test:i18n:country:clear', { code })
  )
}

/**
 * Clear an owned locale through its owner, preserving default-locale guards.
 *
 * @param {string} code Owned locale code.
 * @returns {Promise<{code: string}>}
 */
export async function clearLocale(code) {
  return /** @type {Promise<{code: string}>} */ (
    sendCommand('test:i18n:locale:clear', { code })
  )
}

/**
 * Create a whole example installation at once, without replacing an existing
 * row other than a reserved locale; a refusal leaves nothing behind.
 *
 * @param {I18nExampleInstallation} installation Languages, countries and locales.
 * @returns {Promise<InstalledI18nExample>}
 */
export async function installExampleInstallation(installation) {
  return /** @type {Promise<InstalledI18nExample>} */ (
    sendCommand('test:i18n:example:install', installation)
  )
}

/**
 * Clear an owned example installation at once; an absent code is already clean.
 *
 * @param {I18nExampleCodes} codes Addresses the installation reported.
 * @returns {Promise<I18nExampleCodes>} The codes as sent.
 */
export async function clearExampleInstallation(codes) {
  return /** @type {Promise<I18nExampleCodes>} */ (
    sendCommand('test:i18n:example:clear', codes)
  )
}

/**
 * Make one built-in language available for a browser test through its owner.
 *
 * @param {string} code Two-letter language code from the built-in catalog.
 * @returns {Promise<void>}
 */
export async function switchLanguageOn(code) {
  await sendCommand('test:i18n:language:on', { code })
}

/**
 * Switch off one built-in language through its owner before a browser test.
 *
 * @param {string} code Two-letter language code from the built-in catalog.
 * @returns {Promise<void>}
 */
export async function switchLanguageOff(code) {
  await sendCommand('test:i18n:language:off', { code })
}

/**
 * Remove a browser test's built-in language fixture through its owner.
 *
 * @param {string} code Two-letter language code of the fixture to remove.
 * @returns {Promise<void>}
 */
export async function deleteLanguage(code) {
  await sendCommand('test:i18n:language:delete', { code })
}

/**
 * Switch on a built-in locale (countryless or language-COUNTRY pair) through its owner.
 *
 * @param {string} code Two-letter language code or language-COUNTRY pair.
 * @returns {Promise<void>}
 */
export async function switchLocaleOn(code) {
  await sendCommand('test:i18n:locale:on', { code })
}

/**
 * Remove a non-default built-in countryless locale fixture through its owner.
 *
 * @param {string} code Two-letter code of the countryless locale to remove.
 * @returns {Promise<void>}
 */
export async function deleteLocale(code) {
  await sendCommand('test:i18n:locale:delete', { code })
}

/**
 * Make one built-in country available for a browser test through its owner.
 *
 * @param {string} code Two-letter country code from the built-in catalog.
 * @returns {Promise<void>}
 */
export async function switchCountryOn(code) {
  await sendCommand('test:i18n:country:on', { code })
}

/**
 * Switch off one built-in country through its owner before a browser test.
 *
 * @param {string} code Two-letter country code from the built-in catalog.
 * @returns {Promise<void>}
 */
export async function switchCountryOff(code) {
  await sendCommand('test:i18n:country:off', { code })
}

/**
 * @typedef {object} CountryStateReply
 * @property {string} code Two-letter country code that was written.
 * @property {boolean} enabled Switch value that was written.
 * @property {string|null} defaultLocale Locale that was written, or null when none.
 * @property {{enabled: boolean, defaultLocale: string|null}} previous
 *   Switch and locale found before the write. The locale may be null.
 */

/**
 * Set one country's switch and default locale through its owner.
 *
 * @param {object} options
 * @param {string} options.code Two-letter country code.
 * @param {boolean} options.enabled Switch value to write.
 * @param {string|null} options.defaultLocale Locale to write, or null when none.
 * @returns {Promise<CountryStateReply>}
 */
export async function setCountry({ code, enabled, defaultLocale }) {
  return /** @type {Promise<CountryStateReply>} */ (
    sendCommand('test:i18n:country:set', { code, enabled, defaultLocale })
  )
}

/**
 * Name the country of every new connection on the stand.
 *
 * The substitution applies to new connections only. An open tab keeps the
 * country it already has until it reconnects.
 *
 * @param {string|null} country Two uppercase letters, or null.
 * @returns {Promise<{country: string|null, previous: string|null}>}
 */
export async function setConnectionCountry(country) {
  return /** @type {Promise<{country: string|null, previous: string|null}>} */ (
    sendCommand('test:i18n:connection-country', { country })
  )
}

/**
 * Create the fixed language names fixture through its owner and await commit.
 *
 * @returns {Promise<void>}
 */
export async function seedLanguageNamesFixture() {
  await sendCommand('test:i18n:language-names:seed', {})
}

/**
 * Remove only the fixed language names fixture and await the owner's reply.
 *
 * @returns {Promise<void>}
 */
export async function clearLanguageNamesFixture() {
  await sendCommand('test:i18n:language-names:clear', {})
}

/**
 * Create the fixed country names fixture through its owner and await commit.
 *
 * @returns {Promise<void>}
 */
export async function seedCountryNamesFixture() {
  await sendCommand('test:i18n:country-names:seed', {})
}

/**
 * Remove only the fixed country names fixture and await the owner's reply.
 *
 * @returns {Promise<void>}
 */
export async function clearCountryNamesFixture() {
  await sendCommand('test:i18n:country-names:clear', {})
}
