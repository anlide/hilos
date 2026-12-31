// The stand's synthetic npm registry for Unicode CLDR packages (HIL-2947). The
// gateway serves stand-owned archives at npm-compatible addresses for each key.

import { postToGateway, STAND_GATEWAY_URL } from './standGateway.mjs'

/** The packages available from the stand's synthetic registry. */
export const CLDR_PACKAGES = Object.freeze(
  /** @type {const} */ ([
    'cldr-core',
    'cldr-localenames-full',
    'cldr-numbers-full',
  ]),
)

/** The older synthetic release. */
export const CLDR_RELEASE_OLD = '1.0.0'

/** The newer synthetic release. */
export const CLDR_RELEASE_NEW = '2.0.0'

/** The npm manifest route, with path fields left in place for gateway behavior. */
export const CLDR_MANIFEST_PATH = '/cldr/{key}/{package}/{version}'

/** The npm archive route, with path fields left in place for gateway behavior. */
export const CLDR_ARCHIVE_PATH = '/cldr/{key}/{package}/-/{file}'

/** @typedef {typeof CLDR_PACKAGES[number]} CldrPackage */
/** @typedef {typeof CLDR_RELEASE_OLD | typeof CLDR_RELEASE_NEW} CldrReleaseVersion */
/** @typedef {'valid' | 'missing' | 'invalid'} CldrPartMode */
/** @typedef {{ list: 'territories' | 'languages', locale: string, code: string }} CldrOmission */

/**
 * Optional parts and omissions for one release. Packages absent from `parts`
 * use the gateway's valid archive; omissions apply to either list.
 *
 * @typedef {object} CldrReleaseOptions
 * @property {Partial<Record<CldrPackage, CldrPartMode>>} [parts] Package modes to publish.
 * @property {CldrOmission[]} [omit] Locale names to leave out of the release.
 */

/**
 * Coin a key scoped to this test's CLDR registry data and gateway behaviors.
 *
 * @returns {string} A fresh key accepted by the gateway.
 */
export function cldrKey() {
  const spread = Math.floor(Math.random() * 36 ** 8)
    .toString(36)
    .padStart(8, '0')

  return `cldr-${Date.now()}-${spread}`
}

/**
 * The npm registry base URL for one test key.
 *
 * @param {string} key The test's `cldrKey()`.
 * @returns {string} The registry base URL, ready to append a package path.
 */
export function cldrBaseUrl(key) {
  return `${STAND_GATEWAY_URL}/cldr/${key}`
}

/**
 * Publish a synthetic release for one test key.
 *
 * Optional fields are sent only when the caller provides them, letting the
 * gateway apply its valid defaults to every unmentioned package and name.
 *
 * @param {string} key The test's `cldrKey()`.
 * @param {CldrReleaseVersion} version The release to replace for this key.
 * @param {CldrReleaseOptions} [options] Package modes and names to omit.
 * @returns {Promise<void>}
 * @throws {Error} When the gateway refuses the release declaration.
 */
export async function publishCldrRelease(key, version, { parts, omit } = {}) {
  await postToGateway('/cldr/test/release', { key, version, parts, omit })
}

/**
 * Forget this key's CLDR releases and queued gateway behaviors.
 *
 * @param {string} key The test's `cldrKey()`.
 * @returns {Promise<void>}
 * @throws {Error} When the gateway refuses the cleanup.
 */
export async function forgetCldr(key) {
  await postToGateway('/cldr/test/forget', { key })
}

/**
 * The key shared by both registry routes for one package and test.
 *
 * @param {string} key The test's `cldrKey()`.
 * @param {CldrPackage} packageName A package in `CLDR_PACKAGES`.
 * @returns {string} The key to pass to `dictateGatewayBehavior`.
 */
export function cldrBehaviorKey(key, packageName) {
  return `${key}:${packageName}`
}

/**
 * The synthetic territory name stored in one locale's release data.
 *
 * @param {CldrReleaseVersion} version The release containing the name.
 * @param {string} locale The locale whose territory list contains the name.
 * @param {string} code The territory code.
 * @returns {string} The stand's synthetic territory name.
 */
export function cldrCountryName(version, locale, code) {
  return `Country ${code} / ${locale} / ${version}`
}

/**
 * The synthetic language name stored in one locale's release data.
 *
 * @param {CldrReleaseVersion} version The release containing the name.
 * @param {string} locale The locale whose language list contains the name.
 * @param {string} code The language code.
 * @returns {string} The stand's synthetic language name.
 */
export function cldrLanguageName(version, locale, code) {
  return `Language ${code} / ${locale} / ${version}`
}
