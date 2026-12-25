import process from 'node:process'
import type { Browser } from '@playwright/test'

import { standAddresses } from '../scripts/standAddresses.mjs'
import {
  deriveTimeoutScale,
  readHostPressure,
} from '../scripts/timeout-scale.mjs'
import { findSessionToken } from './sessionCookie.js'

// A scenario names what it needs of two addresses — one session or two — and
// gets addresses its stand declares for the browser. Whether two of them share a
// session is never read off their names: a throwaway browser context opens one
// address and looks which others the session cookie it got covers. A stand that
// has no such addresses fails the scenario by name instead of skipping it.

/**
 * How long an opened address may take to hand the browser its session cookie, in
 * milliseconds: the page starts its socket, and the handshake answers with the
 * cookie. Scaled by the same host-pressure factor every Playwright cap is.
 */
const SESSION_COOKIE_TIMEOUT_MS =
  5_000 *
  deriveTimeoutScale({
    override: process.env.HILOS_E2E_TIMEOUT_SCALE,
    ...readHostPressure(),
  }).factor

/** Pause between two looks at the cookies of the context, in milliseconds. */
const SESSION_COOKIE_POLL_MS = 50

/**
 * An additional address of the stand whose session is not the primary address's:
 * the same browser is one visitor on the primary address and another one there.
 *
 * @param browser The spec's browser; its own contexts are left alone.
 * @returns The first such address in the declared order, an origin.
 * @throws {Error} When the stand declares no such address.
 */
export async function separateSessionAddress(
  browser: Browser,
): Promise<string> {
  const { primary, additional } = standAddresses()
  const sharing = await addressesSharingSession(browser, primary, additional)
  const separate = additional.find((address) => !sharing.includes(address))
  if (separate === undefined) {
    throw noSuchAddresses('an additional address with a session of its own')
  }

  return separate
}

/**
 * Two additional addresses of the stand under one session cookie: whoever signs
 * in on one of them is signed in on the other.
 *
 * @param browser The spec's browser; its own contexts are left alone.
 * @returns The first such pair, both origins, in the declared order.
 * @throws {Error} When the stand declares no such pair.
 */
export async function sharedSessionAddresses(
  browser: Browser,
): Promise<[string, string]> {
  const { additional } = standAddresses()
  for (const [index, address] of additional.entries()) {
    const [other] = await addressesSharingSession(
      browser,
      address,
      additional.slice(index + 1),
    )
    if (other !== undefined) return [address, other]
  }

  throw noSuchAddresses('two additional addresses under one session cookie')
}

/**
 * Open one address in a context of its own and see which others its session
 * reaches. The context holds nothing but what that address gave it, so another
 * address has the same session there or none.
 *
 * @param browser The spec's browser.
 * @param opened The address to open.
 * @param others The addresses to compare with it.
 * @returns Those of `others` that share its session, in the given order.
 */
async function addressesSharingSession(
  browser: Browser,
  opened: string,
  others: readonly string[],
): Promise<string[]> {
  if (others.length === 0) return []

  const context = await browser.newContext({ ignoreHTTPSErrors: true })
  try {
    const page = await context.newPage()
    // Not gotoPage: nothing on this page is read, and the cookie awaited below
    // comes with the socket's handshake, before any subscription is answered.
    await page.goto(opened)
    const deadline = Date.now() + SESSION_COOKIE_TIMEOUT_MS
    let session = await findSessionToken(context, opened)
    while (session === undefined) {
      if (Date.now() >= deadline) {
        throw new Error(
          `the stand address ${opened} gave the browser no session cookie`,
        )
      }
      await new Promise((resolve) =>
        setTimeout(resolve, SESSION_COOKIE_POLL_MS),
      )
      session = await findSessionToken(context, opened)
    }

    const sharing: string[] = []
    for (const other of others) {
      if ((await findSessionToken(context, other)) === session) {
        sharing.push(other)
      }
    }

    return sharing
  } finally {
    await context.close()
  }
}

/** The refusal of a stand that cannot serve the need, with what it declares. */
function noSuchAddresses(need: string): Error {
  const { primary, additional } = standAddresses()

  return new Error(
    `the stand does not declare ${need}: primary ${primary}, additional ${additional.join(', ') || 'none'}`,
  )
}
