// The stand's flag-icons file host (HIL-2948). The stand gateway serves one
// picture per version and country code at the path the flag-icons package keeps
// it under, and what lies at an address is exactly what a spec put there
// beforehand: an address nobody prepared answers 404.
//
// The key of the test is a part of the ADDRESS, so parallel tests read files of
// their own although they name the same version and the same country. The
// versions are conditional and the pictures are the stand's own: one good
// picture per version, the same for every country. What a spec tells apart is
// an old file from a new one, not one country from another.
//
// A one-time refusal is not a mode of the file. It is the gateway's own lever,
// `dictateGatewayBehavior` from standGateway.mjs, declared for `FLAG_IMAGE_PATH`
// and `flagImageBehaviorKey()`; the file stays, and the next read gets it.

import { postToGateway, STAND_GATEWAY_URL } from './standGateway.mjs'

/**
 * The route a picture is read at, placeholders included — the path
 * `dictateGatewayBehavior` and `releaseGatewayAnswer` take for it.
 */
export const FLAG_IMAGE_PATH =
  '/flag-icons/{key}/{version}/flags/4x3/{code}.svg'

/**
 * A version the stand has pictures for, the older one first. Both are stand-ins:
 * the pictures behind them are the stand's own.
 *
 * @typedef {'v1.0.0' | 'v2.0.0'} FlagIconsVersion
 */

/**
 * What lies at an address: the good picture of its version, nothing, or a picture
 * that breaks off inside a tag, served as an SVG all the same.
 *
 * @typedef {'valid' | 'missing' | 'invalid'} FlagImageMode
 */

/**
 * Coin a key no other test's addresses carry.
 *
 * @returns {string} A fresh key.
 */
export function flagIconsKey() {
  const spread = Math.floor(Math.random() * 36 ** 8)
    .toString(36)
    .padStart(8, '0')

  return `flags-${Date.now()}-${spread}`
}

/**
 * Say what lies at one address from now on. It holds for every read until the
 * spec says otherwise or forgets the key.
 *
 * @param {string} key The test's `flagIconsKey()`.
 * @param {FlagIconsVersion} version The version of the package.
 * @param {string} code The country, as two lowercase letters.
 * @param {FlagImageMode} mode What a read finds there.
 * @returns {Promise<void>}
 * @throws {Error} When the gateway refuses the preparation.
 */
export async function setFlagImage(key, version, code, mode) {
  await postToGateway('/flag-icons/test/image', { key, version, code, mode })
}

/**
 * Drop every file of one key and the unspent behaviors and releases declared for
 * its addresses. Other keys keep theirs, and a repeated cleanup is not an error.
 *
 * @param {string} key The test's `flagIconsKey()`.
 * @returns {Promise<void>}
 * @throws {Error} When the gateway refuses the cleanup.
 */
export async function forgetFlagIcons(key) {
  await postToGateway('/flag-icons/test/forget', { key })
}

/**
 * The address of one picture, as the runner reaches the gateway.
 *
 * @param {string} key The test's `flagIconsKey()`.
 * @param {FlagIconsVersion} version The version of the package.
 * @param {string} code The country, as two lowercase letters.
 * @returns {string} The full URL.
 */
export function flagImageUrl(key, version, code) {
  const path = FLAG_IMAGE_PATH.replace('{key}', key)
    .replace('{version}', version)
    .replace('{code}', code)

  return `${STAND_GATEWAY_URL}${path}`
}

/**
 * The key a gateway behavior of one picture is declared by, beside
 * `FLAG_IMAGE_PATH`.
 *
 * @param {string} key The test's `flagIconsKey()`.
 * @param {FlagIconsVersion} version The version of the package.
 * @param {string} code The country, as two lowercase letters.
 * @returns {string} The key to pass to `dictateGatewayBehavior`.
 */
export function flagImageBehaviorKey(key, version, code) {
  return `${key}:${version}:${code}`
}
