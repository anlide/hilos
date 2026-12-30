import { createHash } from 'node:crypto'
import { once } from 'node:events'
import { connect } from 'node:tls'
import type { Page } from '@playwright/test'
import { test as base, expect } from '../test.js'

import {
  PASSWORD,
  addVirtualAuthenticator,
  addressMoveFixtures,
  type AddressMove,
  chooseAccount,
  cleanupFixtures,
  clickSubmit,
  confirmConsent,
  createTestUser,
  expectOAuthCallback,
  gotoPage,
  logout,
  readPrimaryLinkUrl,
  signUpAs,
  type TestCleanup,
  typeInto,
  uniqueEmail,
  waitForProviderWindow,
} from '../../../../../framework/frontend/e2e/index.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { standAddresses } from '../../../../../framework/frontend/scripts/standAddresses.mjs'
import { declareOAuthAccount } from '../../../../../framework/frontend/scripts/standOAuth.mjs'
import { seedTestUser } from '../../../../../framework/frontend/scripts/testUser.mjs'

// An installation moves to another primary address: the first entry of
// HILOS_ORIGINS changes, the daemon restarts, and the former address stays one of
// the installation's. A passkey and a provider reopen the same accounts on
// the new address, and letters name it wherever they were ordered. The daemon is
// recreated twice on the way, so this runs in a cycle of its own
// (playwright.address-move.config.ts).

const test = base.extend<{ addressMove: AddressMove; cleanup: TestCleanup }>({
  addressMove: addressMoveFixtures,
  cleanup: cleanupFixtures,
})

// Chromium fetches /.well-known/webauthn outside the page's context, where
// ignoreHTTPSErrors has no effect. Both addresses use the same test nginx.
// Trust its self-signed key for this browser, including that internal request.
test.use({
  launchOptions: async ({ launchOptions }, use) => {
    const { hostname, port } = new URL(standAddresses().primary)
    const socket = connect({
      host: hostname,
      port: Number(port || 443),
      servername: hostname,
      rejectUnauthorized: false,
    })
    let pin: string
    try {
      await once(socket, 'secureConnect')
      const certificate = socket.getPeerX509Certificate()
      if (!certificate) throw new Error('Missing test nginx certificate')
      pin = createHash('sha256')
        .update(certificate.publicKey.export({ type: 'spki', format: 'der' }))
        .digest('base64')
    } finally {
      socket.destroy()
    }

    await use({
      ...launchOptions,
      args: [
        ...(launchOptions.args ?? []),
        `--ignore-certificate-errors-spki-list=${pin}`,
      ],
    })
  },
})

/**
 * Order the sign-in letter of a person without a password and check that the
 * delivered link is whole and targets the expected primary address.
 *
 * @param page The page to order it on; a guest there.
 * @param address The address of the installation to order it at.
 * @param email The person's email.
 * @param expectedPrimary The primary origin the link in the letter must carry.
 */
async function expectSignInLetter(
  page: Page,
  address: string,
  email: string,
  expectedPrimary: string,
): Promise<void> {
  await gotoPage(expect, page, `${address}/profile`)
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await typeInto(page.getByTestId('auth-identifier'), email)
  await clickSubmit(expect, page.getByTestId('auth-icon-magic-link'))
  await expect(page.getByTestId('auth-code')).toBeVisible()

  await readPrimaryLinkUrl(expect, email, expectedPrimary)
}

test('people keep their accounts when the installation moves to another primary address', async ({
  addressMove,
  browser,
  cleanup,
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

  const keyContext = await browser.newContext({ ignoreHTTPSErrors: false })
  cleanup.defer(() => keyContext.close())
  const keyPage = await keyContext.newPage()
  const keyOwner =
    await test.step('another person adds a passkey on the original address and signs out', async () => {
      await addVirtualAuthenticator(keyPage)
      const user = await createTestUser(expect, keyPage)
      await gotoPage(
        expect,
        keyPage,
        resolveHilosPath(HilosPages.PROFILE_SIGN_IN),
      )
      await clickSubmit(expect, keyPage.getByTestId('profile-sign-in-add'))
      await typeInto(keyPage.getByTestId('step-up-password'), PASSWORD)
      await clickSubmit(
        expect,
        keyPage.getByTestId('profile-sign-in-add-step-up-confirm'),
      )
      await clickSubmit(expect, keyPage.getByTestId('profile-passkey-add'))
      await expect(
        keyPage.getByTestId('profile-sign-in-add-modal'),
      ).toHaveCount(0)
      await expect(keyPage.getByTestId('identity-passkey-added')).toBeVisible()
      const origin = new URL(keyPage.url()).origin
      await logout(expect, keyPage)

      return { name: user.name, origin }
    })

  const { primary, former } =
    await test.step('the installation moves to another primary address', () =>
      addressMove.move())

  await test.step('the original passkey opens the same profile on the new primary address', async () => {
    expect(keyOwner.origin).toBe(former)
    const profile = primary + resolveHilosPath(HilosPages.PROFILE)
    await gotoPage(expect, keyPage, profile)
    await expect(keyPage.getByTestId('auth-surface')).toBeVisible()
    await expect(keyPage).toHaveURL(profile)
    await expect(keyPage.getByTestId('auth-identifier')).toHaveValue('')
    await keyPage.getByTestId('auth-icon-passkey').click()
    await expect(keyPage.getByTestId('auth-surface')).toHaveCount(0)
    await expect(keyPage.getByTestId('profile-name')).toBeVisible()
    await expect(keyPage.getByTestId('profile-name')).toHaveText(keyOwner.name)
    await expect(keyPage).toHaveURL(profile)
  })

  await test.step('the provider signs the same person in on the new primary address', async () => {
    await gotoPage(expect, page, `${primary}/profile`)
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    const opening = waitForProviderWindow(page)
    await page.getByTestId('auth-icon-oauth-google').click()
    const providerWindow = await opening
    await chooseAccount(providerWindow, account)
    // A return to the former address would sign the person in just as well
    // (HIL-2827), so only the address itself shows that the callback moved.
    await Promise.all([
      expectOAuthCallback(expect, providerWindow, primary),
      confirmConsent(providerWindow),
    ])
    await expect(page.getByTestId('profile-name')).toHaveText(name)
    expect(new URL(page.url()).origin).toBe(primary)
  })

  const guestContext = await browser.newContext()
  cleanup.defer(() => guestContext.close())
  const guest = await guestContext.newPage()

  await test.step('a letter ordered on the former address leads to the new primary one', async () => {
    await expectSignInLetter(guest, former, email, primary)
  })

  await test.step('the next preparation brings a stand left moved back to its own address', async () => {
    await addressMove.prepare()

    await expectSignInLetter(guest, former, member.email, former)
  })
})
