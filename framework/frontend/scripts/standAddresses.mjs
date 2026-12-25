// The addresses the browser of the current stand opens, as its e2e runner
// declares them: BASE_URL is the primary one, STAND_ADDITIONAL_ORIGINS lists the
// others, comma separated the way HILOS_ORIGINS is. Only what the browser reaches
// inside the stand's network is declared, so a published localhost port is not.
//
// This module says what the stand declares. Which two of these addresses share a
// session is a question for a real browser: framework/frontend/e2e/standAddresses.ts.

import process from 'node:process'
import { URL } from 'node:url'

/** The runner's variable holding the primary address. */
const PRIMARY_VAR = 'BASE_URL'

/** The runner's variable listing the additional addresses. */
const ADDITIONAL_VAR = 'STAND_ADDITIONAL_ORIGINS'

/** scheme://host[:port], with at most a trailing slash after it. */
const ORIGIN_FORM = /^https?:\/\/[^\s/?#@]+\/?$/

/**
 * The stand's addresses, each an origin without a trailing slash.
 *
 * @typedef {object} StandAddresses
 * @property {string} primary The address of BASE_URL.
 * @property {string[]} additional The others, in the declared order; empty when none is declared.
 */

/**
 * Read the stand's addresses from the runner's environment, at the call.
 *
 * @returns {StandAddresses} The declared addresses.
 * @throws {Error} When BASE_URL is not set, or an entry of either variable is not
 *   an origin.
 */
export function standAddresses() {
  const primary = process.env[PRIMARY_VAR]
  if (primary === undefined || primary.trim() === '') {
    throw new Error(
      `${PRIMARY_VAR} is not set: the e2e runner names its stand address in its docker-compose.test.yml`,
    )
  }
  const additional = process.env[ADDITIONAL_VAR] ?? ''

  return {
    primary: originOf(PRIMARY_VAR, primary),
    additional:
      additional.trim() === ''
        ? []
        : additional.split(',').map((entry) => originOf(ADDITIONAL_VAR, entry)),
  }
}

/**
 * @param {string} name The variable the entry came from.
 * @param {string} entry One address as written there.
 * @returns {string} Its origin, without a trailing slash.
 * @throws {Error} When the entry is not scheme://host[:port].
 */
function originOf(name, entry) {
  const address = entry.trim()
  if (!ORIGIN_FORM.test(address) || !URL.canParse(address)) {
    throw new Error(
      `${name} holds "${address}", which is not an origin of the form scheme://host[:port]`,
    )
  }

  return new URL(address).origin
}
