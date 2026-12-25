import type { Page } from '@playwright/test'
import { test as base, expect } from '../test.js'

import {
  addressMoveFixtures,
  type AddressMove,
  clickSubmit,
  gotoPage,
  signInAs,
  signUpAs,
  typeInto,
  uniqueEmail,
} from '../../../../../framework/frontend/e2e/index.js'
import { readMagicLinkUrl } from '../../../../../framework/frontend/scripts/mail.mjs'
import { declareOAuthAccount } from '../../../../../framework/frontend/scripts/standOAuth.mjs'
import { seedTestUser } from '../../../../../framework/frontend/scripts/testUser.mjs'

// An installation moves to another primary address: the first entry of
// HILOS_ORIGINS changes, the daemon restarts, and the former address stays one of
// the installation's. People keep their accounts, a provider brings them back to
// the new address, and letters name it wherever they were ordered. The daemon is
// recreated twice on the way, so this runs in a cycle of its own
// (playwright.address-move.config.ts).

const test = base.extend<{ addressMove: AddressMove }>({
  addressMove: addressMoveFixtures,
})

/**
 * Order the sign-in letter of a person without a password and read the address its
 * link leads to.
 *
 * @param page The page to order it on; a guest there.
 * @param address The address of the installation to order it at.
 * @param email The person's email.
 * @returns The origin of the link in the letter.
 */
async function signInLetterOrigin(
  page: Page,
  address: string,
  email: string,
): Promise<string> {
  await gotoPage(expect, page, `${address}/profile`)
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await typeInto(page.getByTestId('auth-identifier'), email)
  await clickSubmit(expect, page.getByTestId('auth-icon-magic-link'))
  await expect(page.getByTestId('auth-code')).toBeVisible()

  return new URL(await readMagicLinkUrl(email)).origin
}

test('people keep their accounts when the installation moves to another primary address', async ({
  addressMove,
  browser,
  page,
}) => {
  // Measured at 24 s on a quiet box, 8 s of it in the two recreations of the
  // daemon. Docker has taken up to 28.7 s to return from stopping a container that
  // was already gone, and this cycle has no retry, so both recreations are given
  // that much: 82 s, inside the 90 s of the flat triple.
  test.slow()

  const email = uniqueEmail()
  const name = `Moved ${email.split('@')[0]}`
  const account = await declareOAuthAccount('google', { email, name })

  await test.step('a person signs up through a provider on the primary address', async () => {
    await gotoPage(expect, page, '/profile')
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    const signingUp = signUpAs(page, account)
    await page.getByTestId('auth-icon-oauth-google').click()
    await signingUp
    await expect(page.getByTestId('profile-name')).toHaveText(name)
  })

  // The person of the last letter: a second one to the same address is held for a
  // minute. Made before the stand moves, because a recreated daemon answers before
  // its agents are up, and a command waits for its agent five seconds at most.
  const member = await seedTestUser({
    email: uniqueEmail(),
    passwordHash: null,
  })

  const { primary, former } =
    await test.step('the installation moves to another primary address', () =>
      addressMove.move())

  await test.step('the provider signs the same person in on the new primary address', async () => {
    await gotoPage(expect, page, `${primary}/profile`)
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    const signingIn = signInAs(page, account)
    await page.getByTestId('auth-icon-oauth-google').click()
    await signingIn
    await expect(page.getByTestId('profile-name')).toHaveText(name)
    expect(new URL(page.url()).origin).toBe(primary)
  })

  const guest = await (await browser.newContext()).newPage()

  await test.step('a letter ordered on the former address leads to the new primary one', async () => {
    expect(await signInLetterOrigin(guest, former, email)).toBe(primary)
  })

  await test.step('the next preparation brings a stand left moved back to its own address', async () => {
    await addressMove.prepare()

    expect(await signInLetterOrigin(guest, former, member.email)).toBe(former)
  })
})
