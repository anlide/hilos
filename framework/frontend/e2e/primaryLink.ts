import type { Expect } from '@playwright/test'

import { AUTH_MAGIC_LINK_PATH } from '../core/src/auth/authRoutes.js'
import { readMagicLinkUrl } from '../scripts/mail.mjs'

/**
 * Read the sign-in link out of the delivered letter and prove it is whole: it
 * opens the magic-link return route on the expected primary address, with the
 * recipient's email encoded in the query and a non-empty token beside it.
 *
 * The caller names the expected primary origin explicitly so a link pointing at
 * another address fails before any navigation. The original URL string is
 * returned untouched for the caller to open or inspect.
 *
 * @param expect The calling spec's Playwright expect.
 * @param email The recipient address the letter was sent to.
 * @param primary The expected primary origin, with scheme and port, without a trailing slash.
 * @returns The sign-in URL exactly as the letter spells it.
 */
export async function readPrimaryLinkUrl(
  expect: Expect,
  email: string,
  primary: string,
): Promise<string> {
  const url = await readMagicLinkUrl(email)
  const parsed = new URL(url)
  expect(parsed.origin).toBe(primary)
  expect(parsed.pathname).toBe(AUTH_MAGIC_LINK_PATH)
  expect(parsed.search).toContain(`email=${encodeURIComponent(email)}`)
  expect(parsed.searchParams.get('email')).toBe(email)
  expect(parsed.searchParams.get('token')).toBeTruthy()

  return url
}
